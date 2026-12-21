"""Exercise OpenCode and the PHP validator with a synthetic parser incident on a private network."""
import argparse
import hashlib
import json
import os
import subprocess
import sys
import tempfile
import uuid
from contextlib import contextmanager
from datetime import datetime, timedelta
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "bin"))
import checkout
import worker
from policy import PILOTS

LOOP = checkout.ROOT / "agent-loop"
IMAGE = "python:3.12-slim-bookworm"


def docker(*args):
    return subprocess.run(["docker", *args], env=checkout.docker_env(), check=True,
                          stdout=subprocess.PIPE, text=True, timeout=180).stdout.strip()


@contextmanager
def mock_network(home, source):
    # The only peer is the local fixture. No host ports, Docker socket or provider credentials.
    name = "feed-mock-" + uuid.uuid4().hex
    network = name + "-net"
    override = home / "network.json"
    override.write_text(json.dumps({
        "services": {"agent": {"networks": ["fixture"]}},
        "networks": {"fixture": {"name": network, "external": True}},
    }))

    def compose(service, container):
        command = checkout.compose(service, container)
        index = command.index("run")
        command[index:index] = ["-f", str(override)]
        return command

    command = compose("agent", name)
    config = json.loads(docker(*command[1:command.index("run")], "config", "--format", "json"))
    services = config["services"]
    if (set(services["agent"]["networks"]) != {"fixture"}
            or config["networks"]["fixture"]["name"] != network
            or services["validator"]["network_mode"] != "none"):
        raise RuntimeError("Unexpected smoke network configuration")
    docker("network", "create", "--internal", network)
    try:
        docker("run", "-d", "--rm", "--pull=never", "--read-only", "--log-driver=none",
               "--user", f"{os.getuid()}:{os.getgid()}", "--cap-drop=ALL",
               "--security-opt=no-new-privileges", "--pids-limit=32", "--cpus=0.5",
               "--memory=128m", "--name", name, "--network", network, "--network-alias", "mock",
               "-v", f"{LOOP}:/agent-loop:ro", IMAGE, "python", "-B",
               "/agent-loop/tests/mock_provider.py", "--bind", "0.0.0.0", "--source", source)
        try:
            with patch.object(worker, "compose", compose), patch.dict(os.environ, {"AGENT_MODEL": "company/coder"}):
                yield
        finally:
            checkout.stop(name, checkout.docker_env())
    finally:
        docker("network", "rm", network)


def prepare(home, base, source):
    for folder in ("pending", "runs", "state", "secrets", "workspace"):
        (home / folder).mkdir()
    repo = home / "workspace/laravel-parsing"
    subprocess.run(["git", "clone", "-q", "--no-local", "--no-checkout", "--single-branch",
                    str(base), str(repo)], check=True, timeout=120)
    (repo / "vendor").symlink_to(base / "vendor", target_is_directory=True)
    # Construct a stand-alone config. Never open the runtime secrets directory.
    config = json.loads((LOOP / "config/opencode.example.json").read_text())
    config["providers"]["company"]["settings"] = {"baseURL": "http://mock:8080/v1", "apiKey": "offline-dummy"}
    (home / "secrets/opencode.json").write_text(json.dumps(config))
    now = datetime.now(worker.MSK)
    slot = now.replace(hour=7, minute=0, second=0, microsecond=0)
    weekday = 5 if source == "wb" else 0
    slot -= timedelta(days=(slot.weekday() - weekday) % 7)
    if slot > now:
        slot -= timedelta(days=7)
    data = json.loads((LOOP / f"examples/{source}.json").read_text())
    data["scheduled_for"] = slot.isoformat()
    parser = checkout.git(repo, "show", "HEAD:" + PILOTS[source][0])
    data["parser_sha256"] = hashlib.sha256(parser).hexdigest()
    job = home / "pending" / slot.strftime(source + "-%Y%m%d-%H%M.json")
    job.write_text(json.dumps(data))
    return repo, job


def smoke(home, base, source):
    repo, job = prepare(home, base, source)
    head = checkout.git(repo, "rev-parse", "HEAD")
    limits = json.loads((LOOP / "config/loop.json").read_text())
    limits["timeout_seconds"] = 240
    with mock_network(home, source):
        result = worker.drain(home, limits)
    run, = (home / "runs").iterdir()
    log = (run / "test.log").read_text()
    print(log, end="")
    if result or job.exists():
        raise RuntimeError((run / "report.md").read_text())
    usage = json.loads((run / "usage.json").read_text())
    if usage != {"input": 56, "output": 20, "complete": True}:
        raise RuntimeError(f"Unexpected synthetic usage: {usage}")
    branch = "agent-fix/" + job.stem
    files = checkout.git(repo, "diff", "--name-only", "HEAD", branch).decode().splitlines()
    date = job.stem.split("-")[1]
    expected = [PILOTS[source][0], f"tests/Unit/AgentLoop{source.capitalize()}{date}Test.php"]
    if (head != checkout.git(repo, "rev-parse", "HEAD") or files != expected
            or log.count("failures=1") != 2 or log.count("failures=0") != 3
            or not (run / "fix.mbox").stat().st_size or not (run / "diff.patch").stat().st_size):
        raise RuntimeError("Unexpected branch, artifacts or test results")
    print(f"OK: offline {source} repair, synthetic usage", usage, "files", files)


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("--home", required=True, type=Path, help="Use only the prepared clone and its vendor directory.")
    cli.add_argument("--source", choices=PILOTS, help="Defaults to both pilot parsers, one at a time.")
    args = cli.parse_args()
    base = args.home.resolve() / "workspace/laravel-parsing"
    if not os.getuid() or not os.getgid() or not (base / "vendor/bin/pest").is_file():
        cli.error("An unprivileged user and a prepared development clone are required")
    os.umask(0o077)
    for source in ([args.source] if args.source else PILOTS):
        with tempfile.TemporaryDirectory(prefix="feed-smoke-") as tmp:
            smoke(Path(tmp), base, source)
