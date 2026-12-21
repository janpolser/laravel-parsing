"""Drain the file inbox on notification, or reproduce a single incident without a model."""
import argparse
import fcntl
import hashlib
import json
import os
import re
import shutil
import signal
import sqlite3
import stat
import sys
import tempfile
import uuid
from datetime import datetime, timedelta, timezone
from pathlib import Path

from checkout import ROOT, compose, docker_env, export, git, pest, publish, stop, validate
from policy import PILOTS, REPLAY, REGRESSION, incident, validate_edits
from usage import run_generation


def diagnostic(error):
    # Never echo third-party exceptions, commands, secrets or arbitrary filenames.
    if type(error) is RuntimeError:
        return str(error)
    if isinstance(error, sqlite3.IntegrityError):
        return "Attempt already reserved for this source and slot"
    return type(error).__name__


MSK = timezone(timedelta(hours=3))


def reserve(db, key, limits, now):
    # The worker holds an exclusive flock for the entire drain. A crash or
    # incomplete provider response leaves the full reservation charged.
    db.execute("""CREATE TABLE IF NOT EXISTS attempts (
        id TEXT PRIMARY KEY, day TEXT, input INTEGER, output INTEGER, complete INTEGER)""")
    day = now.date().isoformat()
    used = db.execute("SELECT COALESCE(SUM(input),0), COALESCE(SUM(output),0) FROM attempts WHERE day=?",
                      (day,)).fetchone()
    budgets = [min(limits[k + "_per_run"], limits[k + "_per_day"] - used[i])
               for i, k in enumerate(("input", "output"))]
    if min(budgets) <= 0:
        raise RuntimeError("Daily budget exhausted")
    with db:
        db.execute("INSERT INTO attempts VALUES (?,?,?,?,0)", (key, day, *budgets))
    return budgets


def generate(run, repo_home, edit, inputs, limits, key):
    private = repo_home / "secrets/opencode.json"
    model = os.environ.get("AGENT_MODEL", "")
    if (not re.fullmatch(r"[a-zA-Z0-9_-]+/[a-zA-Z0-9_./-]+", model)
            or private.is_symlink() or not private.is_file() or private.stat().st_mode & 0o077):
        raise RuntimeError("Private provider settings unavailable")
    name = "feed-agent-" + uuid.uuid4().hex
    env = docker_env() | {"AGENT_WORKSPACE": str(edit), "AGENT_INPUT": str(inputs),
                          "AGENT_OPENCODE_CONFIG": str(private), "AGENT_MODEL": model}
    db = sqlite3.connect(repo_home / "state/attempts.sqlite")
    try:
        cap_in, cap_out = reserve(db, key, limits, datetime.now(MSK))
        try:
            run_generation(compose("agent", name), env, run, timeout=limits["timeout_seconds"],
                           max_input=cap_in, max_output=cap_out)
        except BaseException:
            stop(name, env)
            raise
        finally:
            if (run / "usage.json").is_file():
                usage = json.loads((run / "usage.json").read_text())
                incoming, outgoing = usage["input"], usage["output"]
                if not usage["complete"]:
                    incoming, outgoing = max(incoming, cap_in), max(outgoing, cap_out)
                with db:
                    db.execute("UPDATE attempts SET input=?, output=?, complete=? WHERE id=?",
                               (incoming, outgoing, usage["complete"], key))
    finally:
        db.close()


def process(home, job, check_only, limits):
    data = incident(job)
    source = data["source"]
    slot = datetime.fromisoformat(data["scheduled_for"])
    key = source + "-" + slot.strftime("%Y%m%d-%H%M")
    if source not in limits["enabled_sources"]:
        raise ValueError("Source disabled")
    if not check_only:
        age = datetime.now(MSK) - slot
        if job.name != key + ".json" or not timedelta() <= age < timedelta(days=7):
            raise ValueError("Unexpected or expired incident")

    repo = home / "workspace/laravel-parsing"
    if (repo.resolve() != repo or repo == ROOT or not (repo / ".git").is_dir()
            or not (repo / "vendor/bin/pest").is_file()):
        raise RuntimeError("A separate development clone is required")
    base = git(repo, "rev-parse", "--verify", "HEAD^{commit}").decode().strip()
    parser = PILOTS[source][0]
    if not check_only and data.get("parser_sha256") != hashlib.sha256(git(repo, "show", base + ":" + parser)).hexdigest():
        raise RuntimeError("Parser version mismatch")
    run = Path(tempfile.mkdtemp(prefix=key + "-", dir=home / "runs"))
    print(run, flush=True)
    inputs = run / "inputs"
    inputs.mkdir()
    content = json.dumps(data, ensure_ascii=False, indent=2) + "\n"
    (inputs / "incident.json").write_text(content)
    shutil.copyfile(ROOT / "agent-loop/replay" / (source + ".php"), inputs / "replay.php")
    report = [f"# {source} · {slot.isoformat()}", "", f"База проверки — {base}.",
              "Изменились поля " + ", ".join(data["missing"]) + ".",
              "HTTP-ответы подменены. Реальный сайт и полный сбор не проверялись."]
    phase = "Воспроизведение ошибки"
    try:
        with tempfile.TemporaryDirectory(dir=home / "runs") as tmp, (run / "test.log").open("w") as log:
            checkout = Path(tmp) / "checkout"
            original = export(repo, base, checkout, inputs, source)
            pest(checkout, log, [REPLAY], red=True, sentinel=True)
            report.append("На исходном коде тест подтвердил несовместимость формата API.")
            if check_only:
                report.append("Диагностика завершена без вызова модели.")
                return run
            phase = "Подготовка исправления"
            edit = Path(tmp) / "edit"
            for rel, body in original.items():
                (edit / rel).parent.mkdir(parents=True, exist_ok=True)
                (edit / rel).write_bytes(body)
            # Do not pay for an incident already cancelled while running the preflight.
            if incident(job) != data:
                raise RuntimeError("Incident changed during replay")
            generate(run, home, edit, inputs, limits, key)
            phase = "Проверка области изменений"
            changes = validate_edits(edit, source, original, data)
            phase = "Проверка тестов, синтаксиса и стиля"
            validate(checkout, source, changes, log)
            phase = "Создание локальной ветки"
            branch = "agent-fix/" + key
            if incident(job) != data or git(repo, "rev-parse", "HEAD").decode().strip() != base:
                raise RuntimeError("Incident or development base changed during validation")
            regression = "tests/Unit/AgentLoop" + source.capitalize() + slot.strftime("%Y%m%d") + "Test.php"
            if git(repo, "ls-tree", base, "--", regression):
                raise RuntimeError("Regression file already exists")
            changes[regression] = changes.pop(REGRESSION)
            commit = publish(repo, base, run, branch, changes)
            (run / "fix.mbox").write_bytes(git(repo, "format-patch", "-1", "--stdout", commit))
            stat_text = git(repo, "diff", "--shortstat", base, commit).decode().strip()
            report.extend(["", "## Готово к ручной проверке", "",
                           f"Локальная ветка {branch}, коммит {commit}.",
                           f"Изменены {parser} и {regression}. {stat_text}.",
                           "Новый тест падал до исправления. Повторный запуск, тесты источника, PHP lint и Pint прошли.",
                           "Изменения сохранены в diff.patch, результаты в test.log.",
                           "Проверить совместимость со старой схемой, ограничения запросов и полноту XML.",
                           "После ревью в отдельной ветке с проверенной базой можно выполнить git am < fix.mbox.",
                           "Для отката применённого изменения использовать git revert с хешем созданного коммита."])
            return run
    except Exception as error:
        report.extend(["", f"Остановка на этапе «{phase}». {diagnostic(error)}.",
                       "Исправление не одобрено. Проверить test.log и доступность изолированной среды."])
        raise
    finally:
        (run / "report.md").write_text("\n\n".join(line for line in report if line) + "\n")


def terminate(signum, frame):
    raise SystemExit(128 + signum)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--home", required=True, type=Path)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--check", type=Path, help="Offline replay only. No queue acknowledgement or model call.")
    mode.add_argument("--drain", action="store_true", help="Consume queued incidents, enabling model calls.")
    args = parser.parse_args()
    os.umask(0o077)
    signal.signal(signal.SIGTERM, terminate)
    home = args.home.resolve()
    if not os.getuid() or not os.getgid() or home.is_relative_to(ROOT):
        parser.error("Use an unprivileged user and a separate runtime directory")
    for folder in ("pending", "runs", "state"):
        (home / folder).mkdir(parents=True, exist_ok=True, mode=0o700)
    limits = json.loads((ROOT / "agent-loop/config/loop.json").read_text())
    with (home / "state/worker.lock").open("a") as lock:  # Includes the model call and offline validation.
        fcntl.flock(lock, fcntl.LOCK_EX)
        if args.check:
            process(home, args.check, True, limits)
            return 0
        return drain(home, limits)


def drain(home, limits):
    failed = 0
    for path in sorted((home / "pending").glob("*.json")):
        try:
            identity = path.lstat()
        except FileNotFoundError:
            continue  # Cancelled by the feed monitor.
        try:
            if not stat.S_ISREG(identity.st_mode):
                raise ValueError("Invalid inbox entry")
            process(home, path, False, limits)
        except Exception as error:
            print("Incident held for manual review:", diagnostic(error), file=sys.stderr)
            failed = 1
            held = True
        else:
            held = False
        try:
            if os.path.samestat(identity, path.lstat()):
                if held:
                    path.rename(home / "state" / (uuid.uuid4().hex + ".held"))
                else:
                    path.unlink()
        except FileNotFoundError:
            continue
    return failed


if __name__ == "__main__":
    sys.exit(main())
