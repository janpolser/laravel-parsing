import json
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "bin"))
import usage


SECRET = "dummy-private-tool-output"


def step(reason="stop"):
    return {
        "type": "step_finish",
        "part": {
            "id": SECRET, "sessionID": SECRET, "messageID": SECRET,
            "type": "step-finish", "reason": reason, "cost": 0.1,
            "tokens": {
                "input": 10, "output": 5, "reasoning": 2,
                "cache": {"read": 8, "write": 3}, "total": 28,
            },
        },
    }


def emit(*events):
    return "".join(f"print({json.dumps(event)!r}, flush=True)\n" for event in events)


class UsageTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.directory = Path(temp.name)

    def invoke(self, script, **overrides):
        limits = {"max_input": 100, "max_output": 50, "timeout": 5} | overrides
        usage.run_generation(
            [sys.executable, "-u", "-c", script], {"TEST_KEY": SECRET},
            self.directory, **limits,
        )

    def saved(self):
        return json.loads((self.directory / "usage.json").read_text())

    def failure(self, script, **overrides):
        with self.assertRaises(RuntimeError) as error:
            self.invoke(script, **overrides)
        self.assertNotIn(SECRET, str(error.exception))
        self.assertFalse(self.saved()["complete"])
        for path in self.directory.iterdir():
            self.assertNotIn(SECRET, path.read_text())
        return str(error.exception)

    def test_accumulates_cached_and_reasoning_tokens_without_retaining_event_payloads(self):
        script = "import os, sys\nprint(os.environ['TEST_KEY'], file=sys.stderr)\n"
        script += emit(
            {"type": "tool_use", "part": {"args": SECRET}},
            step("tool-calls"), {"type": "text", "part": {"text": SECRET}}, step(),
        )
        with patch.object(usage, "MAX_TRANSCRIPT_STEPS", 1):
            self.invoke(script)
        self.assertEqual(self.saved(), {"input": 42, "output": 14, "complete": True})
        transcript = (self.directory / "transcript.jsonl").read_text().splitlines()
        self.assertEqual([json.loads(line) for line in transcript], [{"step": 1, "input": 21, "output": 7}])

    def test_final_event_without_newline_and_larger_reported_total(self):
        event = step()
        event["part"]["tokens"]["total"] = 31
        self.invoke(f"print({json.dumps(event)!r}, end='')")
        self.assertEqual(self.saved(), {"input": 24, "output": 7, "complete": True})

    def test_each_budget_stops_even_a_still_running_agent(self):
        for limit in [{"max_input": 21}, {"max_output": 7}, {"max_output": 6}]:
            with self.subTest(limit=limit):
                message = self.failure(emit(step()) + "import time; time.sleep(20)", **limit)
                self.assertIn("budget", message)
                self.assertEqual(self.saved(), {"input": 21, "output": 7, "complete": False})

    def test_exhaustion_before_start(self):
        self.failure("open('ran', 'w').close()", max_input=0)
        self.assertFalse((self.directory / "ran").exists())

    def test_invalid_or_incomplete_events_are_not_success(self):
        for script in [
            "", emit({"type": "text", "text": SECRET}), emit(step("tool-calls")),
            emit({"type": "step_finish", "part": {"type": "step-finish"}}),
            emit({"type": "step_finish", "part": None}),
            f"print({SECRET!r})", "print('x' * 2200000)",
        ]:
            with self.subTest(script=script):
                self.failure(script)

    def test_invalid_token_counts(self):
        for value in [False, -1, None, "12", 1.5]:
            with self.subTest(value=value):
                event = step()
                event["part"]["tokens"]["output"] = value
                self.failure(emit(event))

    def test_errors_and_nonzero_exit_keep_only_partial_totals(self):
        for suffix in [emit({"type": "error", "error": SECRET}), "raise SystemExit(4)"]:
            with self.subTest(suffix=suffix):
                self.failure(emit(step()) + suffix)
                self.assertEqual(self.saved(), {"input": 21, "output": 7, "complete": False})

    def test_timeout_covers_unterminated_lines_and_closed_stdout(self):
        for action in ["print('partial', end='')", "import os; os.close(1)"]:
            with self.subTest(action=action):
                message = self.failure(action + "\nimport time; time.sleep(20)", timeout=1)
                self.assertIn("timeout", message)


if __name__ == "__main__":
    unittest.main()
