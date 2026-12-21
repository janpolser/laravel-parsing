import json
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "bin"))
import mock_provider
import policy


class MockProviderTest(unittest.TestCase):
    def test_scripted_openai_stream_produces_only_allowed_edits(self):
        for source in ("wb", "perekrestok"):
            with self.subTest(source=source):
                self.check_stream(source)

    def check_stream(self, source):
        parser, suite = policy.PILOTS[source]
        root = mock_provider.FIXTURES.parent
        original = {name: (root / name).read_bytes() for name in (parser, suite)}
        events = []
        for payload in mock_provider.replies(source):
            content, finish, done = payload.decode().strip().split("\n\n")
            self.assertEqual(done, "data: [DONE]")
            end = json.loads(finish.removeprefix("data: "))
            self.assertEqual(end["usage"]["total_tokens"], 19)
            delta = json.loads(content.removeprefix("data: "))["choices"][0]["delta"]
            events.append((end["choices"][0]["finish_reason"], delta))

        self.assertEqual([reason for reason, _ in events], ["tool_calls"] * 3 + ["stop"])
        calls = [delta["tool_calls"][0]["function"] for _, delta in events[:-1]]
        self.assertEqual([call["name"] for call in calls], ["read", "edit", "write"])
        read, edit, write = [json.loads(call["arguments"]) for call in calls]
        self.assertEqual(read["path"], "/workspace/" + parser)
        self.assertEqual(edit["path"], read["path"])
        self.assertEqual(write["path"], "/workspace/" + policy.REGRESSION)

        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for name, data in original.items():
                (root / name).parent.mkdir(parents=True, exist_ok=True)
                (root / name).write_bytes(data)
            (root / parser).write_bytes(original[parser].replace(edit["oldString"].encode(), edit["newString"].encode()))
            (root / policy.REGRESSION).write_text(write["content"], encoding="utf-8")
            incident = policy.incident(mock_provider.FIXTURES / f"examples/{source}.json")
            changes = policy.validate_edits(root, source, original, incident)
            alias = b"vacancies" if source == "wb" else b"results"
            self.assertIn(alias, changes[parser])
            self.assertNotIn(b"$incident", changes[policy.REGRESSION])
            self.assertIn(alias, changes[policy.REGRESSION])
