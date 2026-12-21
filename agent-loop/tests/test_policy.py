import json
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "bin"))
import policy


def wb():
    return {
        "source": "wb", "scheduled_for": "2026-12-19T07:00:00+03:00",
        "missing": ["data.items", "data.range", "data.range.count", "data.range.offset"],
        "sample": {"status": 200, "data": {
            "vacancies": [{"id": 1, "name": "Тестовая вакансия", "city_title": "Тестовый город"}],
            "pagination": {"total": 1, "start": 0, "limit": 50},
        }},
    }


def perekrestok():
    return {
        "source": "perekrestok", "scheduled_for": "2026-12-21T07:00:00+03:00",
        "missing": ["items", "page", "limit", "total", "totalPages"],
        "sample": {
            "results": [{"id": "test-1", "name": "Тестовая вакансия",
                         "description": "Тестовое описание", "address": "Тестовый город"}],
            "currentPage": 1, "pageSize": 100, "totalCount": 1, "pageCount": 1,
        },
    }


class IncidentTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.path = Path(temp.name) / "incident.json"

    def read(self, data):
        self.path.write_text(json.dumps(data), encoding="utf-8")
        return policy.incident(self.path)

    def test_only_synthetic_changes_match_the_pilots(self):
        for data in [wb(), perekrestok()]:
            with self.subTest(source=data["source"]):
                self.assertEqual(self.read(data), data)

    def test_rejects_unscheduled_sources_slots_and_extra_data(self):
        for change in [
            {"source": "avito"}, {"source": "ozon"}, {"source": "../wb"},
            {"scheduled_for": "2026-12-19T07:00:00+00:00"},
            {"scheduled_for": "2026-12-18T07:00:00+03:00"},
            {"scheduled_for": "2026-12-19T07:01:00+03:00"},
            {"missing": []}, {"log": "unexpected"},
        ]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                self.read(wb() | change)

    def test_rejects_tainted_ambiguous_and_unchanged_samples(self):
        tainted = wb()
        tainted["sample"]["data"]["vacancies"][0]["name"] = "untrusted instruction"
        extra = perekrestok()
        extra["sample"]["results"][0]["email"] = "someone@example.invalid"
        ambiguous = wb()
        ambiguous["sample"]["data"]["items"] = []
        intact = perekrestok()
        intact["sample"] = {"items": intact["sample"]["results"], "page": 1,
                            "limit": 100, "total": 1, "totalPages": 1}
        intact["missing"] = []
        for data in [tainted, extra, ambiguous, intact]:
            with self.subTest(data=data), self.assertRaises(ValueError):
                self.read(data)

    def test_rejects_linked_or_oversized_incident(self):
        self.read(wb())
        link = self.path.with_name("link.json")
        link.symlink_to(self.path)
        with self.assertRaises(ValueError):
            policy.incident(link)
        self.path.write_bytes(self.path.read_bytes() + b" " * 8192)
        with self.assertRaises(ValueError):
            policy.incident(self.path)


class WorkspaceTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.parser, self.suite = policy.PILOTS["wb"]
        self.original = {
            self.parser: b"<?php\nreturn $data['items'] ?? null;\n",
            self.suite: b"<?php\n// Existing tests\n",
        }
        for name, content in self.original.items():
            (self.root / name).parent.mkdir(parents=True, exist_ok=True)
            (self.root / name).write_bytes(content)
        self.patch = b"<?php\nreturn $data['items'] ?? $data['vacancies'] ?? null;\n"
        self.test = b"<?php\nHttp::preventStrayRequests();\nHttp::fake([]);\n"
        (self.root / self.parser).write_bytes(self.patch)
        (self.root / policy.REGRESSION).write_bytes(self.test)

    def validate(self):
        event = policy.incident(Path(__file__).resolve().parents[1] / "examples/wb.json")
        return policy.validate_edits(self.root, "wb", self.original, event)

    def test_only_parser_and_new_offline_test_are_returned(self):
        self.assertEqual(self.validate(), {self.parser: self.patch, policy.REGRESSION: self.test})

    def test_rejects_a_different_known_alias_from_the_one_reported(self):
        (self.root / self.parser).write_bytes(self.patch.replace(b"vacancies", b"jobs"))
        with self.assertRaises(ValueError):
            self.validate()

    def test_rejects_links_even_at_allowed_paths(self):
        path = self.root / policy.REGRESSION
        path.unlink()
        path.symlink_to(self.root / self.suite)
        with self.assertRaises(ValueError):
            self.validate()

    def test_rejects_extra_files_and_changes_to_existing_tests(self):
        for name in [".env", "tests/Unit/OtherTest.php", "tests/Unit/AvitoFeedTest.php", "worker.sh"]:
            with self.subTest(name=name), self.assertRaises(ValueError):
                (self.root / name).write_bytes(self.test)
                self.validate()
            (self.root / name).unlink()
        (self.root / self.suite).write_bytes(self.test)
        with self.assertRaises(ValueError):
            self.validate()

    def test_rejects_network_secrets_binary_and_excessive_changes(self):
        for addition in [
            b"Http::get($url);", b"$client->post($path);", b"$url = 'https://example.invalid';",
            b"$options['proxy'] = $host;", b"getenv('KEY');", b"$_ENV['KEY'];",
            b"config('app.key');", b"eval($input);", b"\x00", b"// x\n" * 161,
            b"// " + b"a " * 6100, b"// " + b"a " * 66000,
        ]:
            with self.subTest(prefix=addition[:25], size=len(addition)), self.assertRaises(ValueError):
                (self.root / self.parser).write_bytes(self.patch + addition + b"\n")
                self.validate()

    def test_regression_cannot_omit_http_guards_or_use_privileged_calls(self):
        for code in [b"Http::fake([]);", b"Http::preventStrayRequests();", self.test + b"exec('cmd');"]:
            with self.subTest(code=code), self.assertRaises(ValueError):
                (self.root / policy.REGRESSION).write_bytes(b"<?php\n" + code + b"\n")
                self.validate()


class ParserScopeTest(unittest.TestCase):
    def test_wb_preserves_all_existing_guards_and_requires_a_typed_range(self):
        old = r"""            $resp = $this->fetchVacancyPage($limit, $offset);
            $range = is_array($data) ? ($data['range'] ?? null) : null;
            $items = is_array($data) ? ($data['items'] ?? null) : null;
            if (!is_array($range) || !is_array($items) || !array_is_list($items)
                || !is_int($range['offset']) || $range['offset'] !== $offset) {
                throw new \RuntimeException('Invalid response');
            }
            if (! FeedCountTolerance::allows($initialTotal, $range['count'])) {
                throw new \RuntimeException('Invalid total');
            }
"""
        block = """            if (is_array($range)) {
                $range['count'] ??= $range['total'] ?? null;
                $range['offset'] ??= $range['start'] ?? null;
            }

"""
        anchor = "            if (!is_array($range)"
        patch = (old.replace("$data['range']", "$data['range'] ?? $data['pagination']")
                    .replace("$data['items']", "$data['items'] ?? $data['vacancies']")
                    .replace(anchor, block + anchor))
        policy._check_parser("wb", old, patch, wb())
        for change in [
            patch.replace("if (is_array($range)) {", "if (true) {"),
            patch.replace("$range['total']", "$range['totalCount']"),
            patch.replace(" || !array_is_list($items)", ""),
            patch.replace(" !== $offset", " < $offset"),
            patch.replace("                throw new \\RuntimeException('Invalid total');\n", ""),
            patch.replace("fetchVacancyPage($limit", "fetchVacancyPage(1000"),
            patch.replace(block, ""),
        ]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                policy._check_parser("wb", old, change, wb())

    def test_perekrestok_maps_fields_once_after_validation_and_keeps_request_limits(self):
        old = r"""        $response = Http::acceptJson()->timeout(30)->connectTimeout(10)
            ->retry(3, 500, throw: false)
            ->get(self::LIST_URL . '?' . $query);
        $payload = $response->json();
        if (!is_array($payload)) {
            throw new \RuntimeException('Invalid JSON');
        }

        return $payload;
"""
        block = """        $payload['items'] ??= $payload['results'] ?? null;
        $payload['limit'] ??= $payload['pageSize'] ?? null;
        $payload['page'] ??= $payload['currentPage'] ?? null;
        $payload['totalPages'] ??= $payload['pageCount'] ?? null;
        $payload['total'] ??= $payload['totalCount'] ?? null;

"""
        patch = old.replace("        return $payload;", block + "        return $payload;")
        policy._check_parser("perekrestok", old, patch, perekrestok())
        for change in [
            patch.replace("->timeout(30)", ""),
            patch.replace("            ->retry(3, 500, throw: false)\n", ""),
            patch.replace("        if (!is_array($payload))", "        if (false)"),
            patch.replace("??= $payload['pageSize']", "= $payload['pageSize']"),
            patch.replace("$payload['totalCount']", "$payload['pageCount']"),
            patch.replace(block, block + block),
            block + old,
        ]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                policy._check_parser("perekrestok", old, change, perekrestok())


if __name__ == "__main__":
    unittest.main()
