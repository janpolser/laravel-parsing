"""Only deterministic examples and narrowly scoped PHP edits cross the model boundary."""
import difflib
import json
import re
from datetime import datetime, timedelta
from pathlib import Path

PILOTS = {
    "wb": ("app/Console/Commands/WB/CollectWbVacancies.php", "tests/Unit/WbCollectionTest.php"),
    "perekrestok": ("app/Console/Commands/Perekrestok/CollectVacancies.php", "tests/Unit/PerekrestokCollectionTest.php"),
}
REGRESSION = "tests/Unit/AgentLoopRegressionTest.php"
REPLAY = "tests/Unit/AgentLoopReplayTest.php"


def incident(path: Path) -> dict:
    if path.is_symlink() or not path.is_file() or path.stat().st_size > 8192:
        raise ValueError("Invalid incident file")
    data = json.loads(path.read_bytes())
    if not isinstance(data, dict) or set(data) - {"parser_sha256"} != {"source", "scheduled_for", "missing", "sample"}:
        raise ValueError("Invalid incident envelope")
    if "parser_sha256" in data and not re.fullmatch(r"[a-f0-9]{64}", data["parser_sha256"]):
        raise ValueError("Invalid parser fingerprint")
    source = data["source"]
    if source not in PILOTS:
        raise ValueError("Source is not enabled")
    slot = datetime.fromisoformat(data["scheduled_for"])
    if (slot.utcoffset() != timedelta(hours=3) or slot.isoformat() != data["scheduled_for"]
            or slot.weekday() != (5 if source == "wb" else 0)
            or (slot.hour, slot.minute, slot.second, slot.microsecond) != (7, 0, 0, 0)):
        raise ValueError("Invalid scheduled slot")

    _renamed_fields(data)
    return data


def _renamed_fields(data: dict) -> dict[str, str]:
    # Rebuild from constants independently of the untrusted inbox. No free text
    # or unrecognized keys are ever forwarded to the model.
    wb = data["source"] == "wb"
    sample = data["sample"]
    fields = sample["data"] if wb else sample
    missing = {}

    def choose(mapping, primary, *alternatives, prefix=""):
        matches = [key for key in (primary, *alternatives) if key in mapping]
        if len(matches) != 1:
            raise ValueError("Ambiguous shape")
        if matches[0] != primary:
            missing[prefix + primary] = matches[0]
        return matches[0]

    items = choose(fields, "items", "vacancies", "results", "jobs", "list", prefix="data." if wb else "")
    if wb:
        page = choose(fields, "range", "pagination", prefix="data.")
        count = choose(fields[page], "count", "total", "totalCount", prefix="data.range.")
        offset = choose(fields[page], "offset", "start", prefix="data.range.")
        expected = {"status": 200, "data": {
            items: [{"id": 1, "name": "Тестовая вакансия", "city_title": "Тестовый город"}],
            page: {count: 1, offset: 0, "limit": 50},
        }}
    else:
        expected = {
            items: [{"id": "test-1", "name": "Тестовая вакансия",
                     "description": "Тестовое описание", "address": "Тестовый город"}],
            choose(fields, "page", "currentPage"): 1,
            choose(fields, "limit", "pageSize"): 100,
            choose(fields, "total", "totalCount"): 1,
            choose(fields, "totalPages", "pageCount"): 1,
        }
    if not missing or data["missing"] != list(missing) or json.dumps(sample, sort_keys=True) != json.dumps(expected, sort_keys=True):
        raise ValueError("Only synthetic contract changes are permitted")
    return missing


FORBIDDEN = re.compile(
    r"avito|\.env\b|\b(?:getenv|putenv|env|config|eval|exec|system|shell_exec|passthru|assert|"
    r"proc_\w+|pcntl_\w+|popen|curl_\w+|fsockopen|stream_\w+|socket_\w+|base64_\w+|"
    r"file_get_contents|file_put_contents|fopen|unlink|symlink|include|require|unserialize)\b|"
    r"\$_(?:SERVER|ENV)|\b(?:Process|DB|Storage|Redis|Cache|Schema|Config)::|\x60|"
    r"\b(?:proxy|proxies|withoutVerifying|withoutMiddleware|skip|markTestSkipped)\b|"
    r"Http::(?:get|post|send|pool|batch|retry)|[a-zA-Z0-9+/]{128,}", re.I,
)


def _check_parser(source: str, old: str, new: str, data: dict):
    """Reconstruct the only permitted changes, preserving all other bytes."""
    if data["source"] != source:
        raise ValueError("Incident source mismatch")

    wb = source == "wb"
    assignments = []
    for path, alias in _renamed_fields(data).items():
        key = path.split(".")[-1]
        if path in ("data.items", "data.range"):
            read = f"$data['{key}'] ?? null"
            if old.count(read) != 1:
                raise ValueError("Unexpected list decoder")
            old = old.replace(read, f"$data['{key}'] ?? $data['{alias}'] ?? null")
        else:
            indent, target = (16, "$range") if wb else (8, "$payload")
            assignments.append(" " * indent + f"{target}['{key}'] ??= {target}['{alias}'] ?? null;")

    if not assignments:
        if new != old:
            raise ValueError("Only the reported field fallbacks may change")
        return

    # The WB range is untrusted until guarded. Perekrestok already checks
    # is_array($payload) immediately before the single return in fetchPage().
    anchor = ("            if (!is_array($range) || !is_array($items) || !array_is_list($items)\n"
              if wb else "        return $payload;\n")
    prefix, _, suffix = old.partition(anchor)
    tail = anchor + suffix
    if old.count(anchor) != 1 or not new.startswith(prefix) or not new.endswith(tail):
        raise ValueError("Unexpected changes outside the response decoder")
    block = new[len(prefix):-len(tail)]
    lines = [line for line in block.split("\n") if line]
    if not block.endswith("\n"):
        raise ValueError("Expected complete fallback statements")
    if wb:
        if lines[:1] != ["            if (is_array($range)) {"] or lines[-1:] != ["            }"]:
            raise ValueError("The range decoder requires an array guard")
        lines = lines[1:-1]
    if sorted(lines) != sorted(assignments):
        raise ValueError("Expected only the reported field assignments")


def validate_edits(folder: Path, source: str, original: dict[str, bytes], data: dict) -> dict[str, bytes]:
    parser, test = PILOTS[source]
    allowed = {parser, test, REGRESSION}
    directories = {p.as_posix() for file in allowed for p in Path(file).parents}
    for path in folder.rglob("*"):
        rel = path.relative_to(folder).as_posix()
        if path.is_symlink() or rel not in (directories if path.is_dir() else allowed):
            raise ValueError("Unexpected file or link")
        if not path.is_dir() and (not path.is_file() or path.stat().st_nlink != 1 or path.stat().st_size > 131072):
            raise ValueError("Unsafe workspace entry")
    if (folder / test).read_bytes() != original[test]:
        raise ValueError("Existing test must be unchanged")

    changes = {}
    for rel in (parser, REGRESSION):
        new = (folder / rel).read_bytes()
        old = original.get(rel, b"")
        if new == old or b"\0" in new or not new.startswith(b"<?php") or not new.endswith(b"\n"):
            raise ValueError("Missing or invalid PHP change")
        if rel == REGRESSION and (b"Http::fake(" not in new or b"Http::preventStrayRequests(" not in new):
            raise ValueError("An offline regression test is required")
        diff = list(difflib.unified_diff(old.decode().splitlines(), new.decode().splitlines(), n=0))
        changed = [line for line in diff[2:] if line.startswith(("+", "-"))]
        additions = "\n".join(line[1:] for line in changed if line.startswith("+"))
        if len(changed) > 160 or len(additions) > 12000 or FORBIDDEN.search(additions):
            raise ValueError("Diff exceeds the allowed scope")
        if rel == parser and re.search(r"https?://|->(?:get|post|send|retry|timeout)\s*\(", additions, re.I):
            raise ValueError("Network changes are forbidden")
        if rel == parser:
            _check_parser(source, old.decode(), new.decode(), data)
        changes[rel] = new
    return changes
