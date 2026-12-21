"""Disposable validation checkout and publication to a new local ref only."""
import io
import os
import shutil
import subprocess
import tarfile
import tempfile
import uuid
import xml.etree.ElementTree as ET
from contextlib import suppress
from pathlib import Path

from policy import PILOTS, REPLAY, REGRESSION

ROOT = Path(__file__).resolve().parents[2]


def git(repo, *args, data=None, index=None):
    env = {"PATH": os.environ["PATH"], "HOME": os.environ["HOME"], "GIT_TERMINAL_PROMPT": "0"}
    if index is not None:
        env["GIT_INDEX_FILE"] = str(index)
    return subprocess.run(
        ["git", "-c", "core.hooksPath=/dev/null", "-C", str(repo), *args],
        input=data, capture_output=True, check=True, env=env, timeout=60,
    ).stdout


def export(repo: Path, base: str, dest: Path, inputs: Path, source: str):
    """Export tracked code only. Never share .git, storage, caches or production env."""
    parser, suite = PILOTS[source]
    # Deployments predating the completion hook have no feed schedule manifest.
    manifest = "agent-loop/config/sources.json"
    optional = [manifest] if git(repo, "ls-tree", base, "--", manifest) else []
    archive = git(repo, "archive", base, "app", "bootstrap", "config", "routes", "artisan",
                  *optional, "composer.json", "phpunit.xml", "pint.json",
                  "tests/Pest.php", "tests/TestCase.php", suite)
    with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
        for member in tar:
            if "avito" not in member.name.lower() and member.isfile():
                tar.extract(member, dest, filter="data")
    for folder in ("bootstrap/cache", "storage/logs", "storage/framework/views", "storage/framework/cache/data"):
        (dest / folder).mkdir(parents=True, exist_ok=True)
    (dest / ".env.testing").write_text("APP_ENV=testing\nLOG_CHANNEL=stderr\nFEED_REQUEST_PACING_ENABLED=false\n")
    shutil.copyfile(inputs / "incident.json", dest / "agent-loop-incident.json")
    shutil.copyfile(inputs / "replay.php", dest / REPLAY)
    shutil.copytree(repo / "vendor", dest / "vendor", ignore=shutil.ignore_patterns(".git", ".env", ".temp"))
    return {path: (dest / path).read_bytes() for path in (parser, suite)}


def compose(service: str, name: str):
    return ["docker", "compose", "--env-file", "/dev/null", "-f", str(ROOT / "docker-compose.agent.yml"),
            "run", "--rm", "-T", "--no-deps", "--name", name, service]


def docker_env():
    return {"PATH": os.environ["PATH"], "HOME": os.environ["HOME"],
            "AGENT_UID": str(os.getuid()), "AGENT_GID": str(os.getgid())}


def stop(name, env):
    # The CLI can exit before the container on timeout. Only touch this run's unique name.
    with suppress(OSError, subprocess.SubprocessError):
        subprocess.run(["docker", "rm", "-f", name], env=env, timeout=20,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def validator(checkout, args, results=None):
    name = "feed-check-" + uuid.uuid4().hex
    env = docker_env() | {"AGENT_CHECKOUT": str(checkout)}
    env["AGENT_RESULTS"] = str(results or checkout.parent / "results")
    Path(env["AGENT_RESULTS"]).mkdir(exist_ok=True)
    try:
        return subprocess.run(compose("validator", name) + args, env=env, timeout=180,
                              stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                              stderr=subprocess.DEVNULL).returncode
    except BaseException:
        stop(name, env)
        raise


def pest(checkout, log, files, *, red=False, sentinel=False):
    # Require a fresh JUnit result. An empty suite, skip or premature exit is not success.
    with tempfile.TemporaryDirectory(dir=checkout.parent) as tmp:
        result = Path(tmp) / "junit.xml"
        code = validator(checkout, ["vendor/bin/pest", "--colors=never", "--do-not-cache-result",
                                    "--cache-directory", "/tmp/pest-cache", "--log-junit", "/results/junit.xml", *files], Path(tmp))
        log.write(f"Pest {', '.join(files)} exit={code}\n")
        if result.is_symlink() or not result.is_file() or result.stat().st_size > 1_000_000:
            raise RuntimeError("Missing or invalid Pest result")
        xml = result.read_bytes()
    if b"<!DOCTYPE" in xml or b"<!ENTITY" in xml:
        raise RuntimeError("Invalid JUnit document")
    report = ET.fromstring(xml)
    cases = report.findall(".//testcase")
    failures = report.findall(".//failure")
    if not cases or report.findall(".//error") or report.findall(".//skipped"):
        raise RuntimeError("Unexpected test error or skip")
    if red:
        if code != 1 or len(failures) != 1 or (sentinel and "AGENT_LOOP_CONTRACT_MISMATCH" not in (failures[0].text or "")):
            raise RuntimeError("Expected failure was not reproduced")
    elif code != 0 or failures:
        raise RuntimeError("Tests failed after the patch")
    log.write(f"Executed {len(cases)} tests, failures={len(failures)}\n")


def validate(checkout, source, changes, log):
    parser, suite = PILOTS[source]
    (checkout / REGRESSION).write_bytes(changes[REGRESSION])
    pest(checkout, log, [REGRESSION], red=True)
    (checkout / parser).write_bytes(changes[parser])
    for args in (["-l", parser], ["-l", REGRESSION], ["vendor/bin/pint", "--test", "--cache-file=/tmp/pint-agent.cache", parser, REGRESSION]):
        code = validator(checkout, args)
        log.write(f"php {' '.join(args)} exit={code}\n")
        if code != 0:
            raise RuntimeError("PHP syntax or Pint validation failed")
    for test in (REPLAY, suite, REGRESSION):
        pest(checkout, log, [test])


def publish(repo: Path, base: str, run: Path, branch: str, changes: dict) -> str:
    """Stage only the approved byte strings, never the sandbox's filesystem."""
    index = run / "index"
    git(repo, "read-tree", base, index=index)
    try:
        for rel, content in changes.items():
            oid = git(repo, "hash-object", "-w", "--stdin", data=content).decode().strip()
            mode = "100644"
            if rel.startswith("app/"):
                mode = git(repo, "ls-tree", base, "--", rel).decode().split()[0]
            elif git(repo, "ls-tree", base, "--", rel):
                raise RuntimeError("Regression test already exists")
            git(repo, "update-index", "--add", "--cacheinfo", mode, oid, rel, index=index)
        git(repo, "diff", "--cached", "--check", base, index=index)
        patch = git(repo, "diff", "--cached", "--no-ext-diff", "--no-textconv", base, index=index)
        tree = git(repo, "write-tree", index=index).decode().strip()
        commit = git(repo, "-c", "user.name=Feed repair", "-c", "user.email=feed-repair@localhost",
                     "commit-tree", tree, "-p", base, "-m", "fix: " + branch).decode().strip()
        (run / "diff.patch").write_bytes(patch)
        git(repo, "update-ref", "refs/heads/" + branch, commit, "")
        return commit
    finally:
        index.unlink(missing_ok=True)
