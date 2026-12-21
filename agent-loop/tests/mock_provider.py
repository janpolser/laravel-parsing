"""One scripted parser repair for an isolated OpenCode smoke run. Never publish this port.

Mount agent-loop read-only. Point company/coder at http://mock:8080/v1 with a
dummy key and use the explicit session title from docker/agent/run.sh. Start a
fresh process per run. Only the two static example files determine the replies.
"""
import argparse
import json
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

FIXTURES = Path(__file__).resolve().parents[1]
PARSERS = {
    "wb": "/workspace/app/Console/Commands/WB/CollectWbVacancies.php",
    "perekrestok": "/workspace/app/Console/Commands/Perekrestok/CollectVacancies.php",
}
REGRESSION = "/workspace/tests/Unit/AgentLoopRegressionTest.php"


def regression(source):
    sample = json.loads((FIXTURES / f"examples/{source}.json").read_text(encoding="utf-8"))["sample"]
    replay = (FIXTURES / f"replay/{source}.php").read_text(encoding="utf-8")
    inline = "    $sample = json_decode('" + json.dumps(sample, ensure_ascii=False) + "', true);\n\n"
    test = replay[:replay.index("    config(")] + inline + replay[replay.index("    $list ="):]
    return test.replace("$incident['sample']", "$sample")


def stream(index, delta, reason):
    def event(data, finish=None, **extra):
        chunk = {
            "id": f"chatcmpl-fixture-{index}", "object": "chat.completion.chunk", "model": "coder",
            "created": 1797854400,
            "choices": [{"index": 0, "delta": data, "finish_reason": finish}], **extra,
        }
        return "data: " + json.dumps(chunk) + "\n\n"

    usage = {
        "prompt_tokens": 14, "completion_tokens": 5, "total_tokens": 19,
        "prompt_tokens_details": {"cached_tokens": 2}, "completion_tokens_details": {"reasoning_tokens": 1},
    }
    return (event({"role": "assistant", **delta}) + event({}, reason, usage=usage) + "data: [DONE]\n\n").encode()


def replies(source):
    parser = PARSERS[source]
    if source == "wb":
        old = "$data['items'] ?? null"
        new = "$data['items'] ?? $data['vacancies'] ?? null"
    else:
        old = "        return $payload;"
        new = """        $payload['items'] ??= $payload['results'] ?? null;
        $payload['page'] ??= $payload['currentPage'] ?? null;
        $payload['limit'] ??= $payload['pageSize'] ?? null;
        $payload['total'] ??= $payload['totalCount'] ?? null;
        $payload['totalPages'] ??= $payload['pageCount'] ?? null;

""" + old
    calls = [
        ("read", {"path": parser}),
        ("edit", {"path": parser, "oldString": old, "newString": new}),
        ("write", {"path": REGRESSION, "content": regression(source)}),
    ]
    for index, (name, args) in enumerate(calls):
        call = {"index": 0, "id": f"call_{index}", "type": "function",
                "function": {"name": name, "arguments": json.dumps(args)}}
        yield stream(index, {"tool_calls": [call]}, "tool_calls")
    yield stream(len(calls), {"content": "Offline parser repair fixture complete."}, "stop")


class Handler(BaseHTTPRequestHandler):
    timeout = 15

    def log_message(self, *args):
        pass

    def do_GET(self):
        self.send_response(204 if self.path == "/health" else 404)
        self.end_headers()

    def do_POST(self):
        if self.path != "/v1/chat/completions":
            return self.send_error(404)
        try:
            remaining = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            return self.send_error(400)
        if not 0 < remaining <= 8 * 1024 * 1024:
            return self.send_error(413)

        # Drain the request without decoding or retaining its messages or tool outputs.
        while remaining:
            size = len(self.rfile.read(min(remaining, 65536)))
            if not size:
                return
            remaining -= size

        payload = next(self.server.replies, None)
        if payload is None:
            return self.send_error(409)
        self.send_response(200)
        self.send_header("Content-Type", "text/event-stream")
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("--bind", default="127.0.0.1")
    cli.add_argument("--port", type=int, default=8080)
    cli.add_argument("--source", choices=PARSERS, required=True)
    args = cli.parse_args()
    with HTTPServer((args.bind, args.port), Handler) as server:
        server.replies = replies(args.source)
        server.serve_forever()
