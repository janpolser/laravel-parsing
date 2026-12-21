"""Offline test harness. No model or Docker. Only repository fixtures execute locally."""
import hashlib
import json
import os
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import unittest
from datetime import datetime, timedelta
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "bin"))
import checkout
import worker
from policy import PILOTS, REGRESSION

ROOT = checkout.ROOT
LIMITS = json.loads((ROOT / "agent-loop/config/loop.json").read_text())


class Export(unittest.TestCase):
    def test_schedule_manifest_is_exported_only_when_present_in_the_base_tree(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            repo = root / "repo"
            subprocess.run(["git", "clone", "-q", "--no-checkout", "--no-local", str(ROOT), str(repo)], check=True)
            (repo / "vendor").mkdir()
            (root / "incident.json").write_text("{}")
            (root / "replay.php").write_text("<?php")
            manifest = "agent-loop/config/sources.json"
            checkout.git(repo, "read-tree", "HEAD")
            checkout.git(repo, "update-index", "--force-remove", manifest)
            old = checkout.git(repo, "write-tree").decode().strip()
            for base, present in (("HEAD", True), (old, False)):
                dest = root / base
                files = checkout.export(repo, base, dest, root, "wb")
                self.assertEqual(set(files), set(PILOTS["wb"]))
                self.assertEqual((dest / manifest).exists(), present)
                self.assertFalse((dest / "agent-loop/bin/worker.py").exists())


class Inbox(unittest.TestCase):
    def test_bad_and_cancelled_jobs_do_not_block_the_next_source(self):
        with tempfile.TemporaryDirectory() as tmp:
            home = Path(tmp)
            (home / "state").mkdir()
            folder = home / "pending"
            folder.mkdir()
            for name in ("b", "c", "d"):
                (folder / (name + ".json")).write_text("{}")
            (folder / "a.json").symlink_to(folder / "d.json")
            seen = []

            def handle(home, job, check_only, limits):
                seen.append(job.name)
                if job.name == "b.json":
                    (folder / "c.json").unlink()

            with patch.object(worker, "process", handle):
                self.assertEqual(worker.drain(home, LIMITS), 1)
            self.assertEqual(seen, ["b.json", "d.json"])
            self.assertEqual(list(folder.iterdir()), [])
            self.assertEqual(len(list((home / "state").glob("*.held"))), 1)


class Budgets(unittest.TestCase):
    def test_one_attempt_per_slot_and_reserved_daily_limits(self):
        db = sqlite3.connect(":memory:")
        self.addCleanup(db.close)
        now = datetime.now(worker.MSK)
        self.assertEqual(worker.reserve(db, "a", LIMITS, now), [600000, 20000])
        with self.assertRaises(sqlite3.IntegrityError):
            worker.reserve(db, "a", LIMITS, now)
        for key in ["b", "c"]:
            worker.reserve(db, key, LIMITS, now)
        with self.assertRaises(RuntimeError):
            worker.reserve(db, "d", LIMITS, now)
        self.assertEqual(worker.reserve(db, "d", LIMITS, now + timedelta(days=1)), [600000, 20000])

    def test_timeout_keeps_reservation_and_never_uses_another_source(self):
        with tempfile.TemporaryDirectory() as tmp:
            home = Path(tmp)
            for name in ("secrets", "state", "run"):
                (home / name).mkdir()
            conf = home / "secrets/opencode.json"
            conf.write_text("{}")
            conf.chmod(0o600)
            with (patch.dict(os.environ, {"AGENT_MODEL": "fake/model"}),
                  patch.object(worker, "run_generation", side_effect=RuntimeError("timeout")) as invoke,
                  patch.object(worker, "stop") as stop):
                with self.assertRaises(RuntimeError):
                    worker.generate(home / "run", home, home / "edit", home / "inputs", LIMITS, "wb-1")
                with self.assertRaises(sqlite3.IntegrityError):
                    worker.generate(home / "run", home, home / "edit", home / "inputs", LIMITS, "wb-1")
                invoke.assert_called_once()
                stop.assert_called_once()


@unittest.skipUnless(shutil.which("php") and (ROOT / "vendor/bin/pest").exists(), "PHP and dev vendor required")
class OfflineRepair(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.home = Path(temp.name)
        self.repo = self.home / "workspace/laravel-parsing"
        self.repo.parent.mkdir()
        (self.home / "runs").mkdir()
        subprocess.run(["git", "clone", "--quiet", "--no-local", "--no-checkout", str(ROOT), str(self.repo)], check=True)
        (self.repo / "vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
        self.before = checkout.git(self.repo, "rev-parse", "HEAD")
        slot = datetime.now(worker.MSK).replace(hour=7, minute=0, second=0, microsecond=0)
        slot -= timedelta(days=(slot.weekday() - 5) % 7)
        if slot > datetime.now(worker.MSK):
            slot -= timedelta(days=7)
        data = json.loads((ROOT / "agent-loop/examples/wb.json").read_text())
        data["scheduled_for"] = slot.isoformat()
        data["parser_sha256"] = hashlib.sha256((ROOT / PILOTS["wb"][0]).read_bytes()).hexdigest()
        self.job = self.home / slot.strftime("wb-%Y%m%d-%H%M.json")
        self.job.write_text(json.dumps(data))

    def local_php(self, folder, args, results=None):
        self.assertFalse((folder / ".git").exists())
        self.assertFalse((folder / ".env").exists())
        self.assertFalse((folder / "app/Console/Commands/Avito").exists())
        args = [str(self.home / "pest-cache") if arg == "/tmp/pest-cache" else arg for arg in args]
        args = [str(results / "junit.xml") if arg == "/results/junit.xml" else
                "--cache-file=" + str(self.home / "pint.cache") if arg.startswith("--cache-file") else arg
                for arg in args]
        env = {"HOME": str(self.home), "PATH": os.environ["PATH"], "APP_ENV": "testing",
               "LOG_CHANNEL": "stderr", "FEED_REQUEST_PACING_ENABLED": "false"}
        test = subprocess.run(["php", *args], cwd=folder, env=env, capture_output=True, timeout=60)
        if test.returncode and (not results or not (results / "junit.xml").exists()):
            self.fail(test.stdout.decode()[-1500:] + test.stderr.decode()[-800:])
        return test.returncode

    def fake_agent(self, run, home, edit, inputs, limits, key):
        parser, suite = PILOTS["wb"]
        self.assertEqual({str(p.relative_to(edit)) for p in edit.rglob("*") if p.is_file()}, {parser, suite})
        command = edit / parser
        command.write_text(command.read_text().replace("$data['items'] ?? null", "$data['items'] ?? $data['vacancies'] ?? null"))
        sample = json.loads((inputs / "incident.json").read_text())["sample"]
        test = (inputs / "replay.php").read_text()
        start = test.index("    config(")
        end = test.index("    $list =")
        test = test[:start] + "    $sample = json_decode('" + json.dumps(sample, ensure_ascii=False) + "', true);\n\n" + test[end:]
        test = test.replace("$incident['sample']", "$sample")
        (edit / REGRESSION).write_text(test)

    def test_failing_replay_to_green_test_and_local_patch(self):
        with patch.object(checkout, "validator", self.local_php), patch.object(worker, "generate", self.fake_agent):
            run = worker.process(self.home, self.job, False, LIMITS)
        self.assertEqual(checkout.git(self.repo, "rev-parse", "HEAD"), self.before)
        branch = "agent-fix/" + self.job.stem
        files = checkout.git(self.repo, "diff", "--name-only", "HEAD", branch).decode().splitlines()
        self.assertEqual(len(files), 2)
        self.assertIn(PILOTS["wb"][0], files)
        self.assertIn("Готово к ручной проверке", (run / "report.md").read_text())
        self.assertTrue((run / "diff.patch").is_file())
        self.assertTrue((run / "fix.mbox").is_file())
        self.assertEqual((run / "test.log").read_text().count("failures=1"), 2)

    def test_changed_parser_or_missing_fingerprint_rejects_job_before_model(self):
        data = json.loads(self.job.read_text())
        data["parser_sha256"] = "0" * 64
        with patch.object(worker, "generate") as generation:
            for field in (True, False):
                if not field:
                    del data["parser_sha256"]
                self.job.write_text(json.dumps(data))
                with self.assertRaisesRegex(RuntimeError, "version mismatch"):
                    worker.process(self.home, self.job, False, LIMITS)
            generation.assert_not_called()

    def test_check_only_reproduces_without_model_or_branch(self):
        with patch.object(checkout, "validator", self.local_php), patch.object(worker, "generate") as generation:
            run = worker.process(self.home, ROOT / "agent-loop/examples/wb.json", True, LIMITS)
        self.assertIn("без вызова модели", (run / "report.md").read_text())
        generation.assert_not_called()
        self.assertFalse((run / "diff.patch").exists())

    def test_unrelated_test_error_never_calls_the_model(self):
        with (patch.object(checkout, "validator", return_value=2),
              patch.object(worker, "generate") as generation, self.assertRaises(RuntimeError)):
            worker.process(self.home, self.job, False, LIMITS)
        generation.assert_not_called()
        self.assertFalse(list((self.home / "runs").glob("*/diff.patch")))
