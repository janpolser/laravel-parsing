"""Run OpenCode with bounded output and persist token counts only (Linux host)."""

import json
import os
import selectors
import signal
import subprocess
import time
from contextlib import suppress
from pathlib import Path

MAX_LINE = 2 * 1024 * 1024
MAX_TRANSCRIPT_STEPS = 512


def _events(stream, deadline):
    # readline() can block past the deadline on a partial line or a quiet process.
    with selectors.DefaultSelector() as selector:
        selector.register(stream, selectors.EVENT_READ)
        pending = bytearray()
        while True:
            remaining = deadline - time.monotonic()
            if remaining <= 0 or not selector.select(remaining):
                raise RuntimeError("Agent timeout")
            chunk = os.read(stream.fileno(), 65536)
            pending.extend(chunk)
            lines = pending.split(b"\n")
            pending = lines.pop() if chunk else bytearray()
            if len(pending) > MAX_LINE:
                raise RuntimeError("Agent event too large")
            for line in lines:
                if len(line) > MAX_LINE:
                    raise RuntimeError("Agent event too large")
                if not line.strip():
                    continue
                event = json.loads(line)
                if not isinstance(event, dict) or not isinstance(event.get("type"), str):
                    raise RuntimeError("Invalid agent event")
                if event["type"] == "error":
                    raise RuntimeError("Agent reported an error")
                if event["type"] == "step_finish":
                    yield event["part"]
            if not chunk:
                return


def _token_counts(tokens):
    cache = tokens["cache"]
    counts = (tokens["input"], tokens["output"], tokens["reasoning"], cache["read"], cache["write"])
    total = tokens.get("total", 0)
    if any(type(n) is not int or not 0 <= n < 2**63 for n in (*counts, total)):
        raise RuntimeError("Invalid agent usage")

    # OpenCode separates cached input and reasoning from regular input and output.
    incoming = tokens["input"] + cache["read"] + cache["write"]
    outgoing = tokens["output"] + tokens["reasoning"]
    if not incoming and not outgoing:
        raise RuntimeError("Missing agent usage")
    return max(incoming, total - outgoing), outgoing


def _save(directory, incoming, outgoing, complete=False):
    data = {"input": incoming, "output": outgoing, "complete": complete}
    temp = directory / ".usage.tmp"
    temp.write_text(json.dumps(data) + "\n", encoding="utf-8")
    temp.replace(directory / "usage.json")


def run_generation(command: list[str], env: dict[str, str], directory: Path, *,
                   timeout: int, max_input: int, max_output: int) -> None:
    incoming = outgoing = steps = 0
    stopped = False
    process = None
    try:
        directory.mkdir(mode=0o700, parents=True, exist_ok=True)
        _save(directory, incoming, outgoing)
        with (directory / "transcript.jsonl").open("w", encoding="utf-8") as transcript:
            if min(timeout, max_input, max_output) <= 0:
                raise RuntimeError("Agent budget exhausted")
            deadline = time.monotonic() + timeout
            process = subprocess.Popen(
                command, cwd=directory, env=env, start_new_session=True,
                stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            )
            for part in _events(process.stdout, deadline):
                if part["type"] != "step-finish":
                    raise RuntimeError("Invalid agent step")
                used_in, used_out = _token_counts(part["tokens"])
                incoming += used_in
                outgoing += used_out
                steps += 1
                stopped = part.get("reason") == "stop"
                _save(directory, incoming, outgoing)
                # Never persist arbitrary event text, provider errors, tool arguments or IDs.
                if steps <= MAX_TRANSCRIPT_STEPS:
                    record = {"step": steps, "input": used_in, "output": used_out}
                    transcript.write(json.dumps(record) + "\n")
                    transcript.flush()
                if incoming >= max_input or outgoing >= max_output:
                    raise RuntimeError("Agent token budget exhausted")

            if process.wait(timeout=max(0, deadline - time.monotonic())) != 0:
                raise RuntimeError("Agent process failed")
            if not steps or not stopped:
                raise RuntimeError("Incomplete agent usage")
        _save(directory, incoming, outgoing, complete=True)
    except subprocess.TimeoutExpired:
        raise RuntimeError("Agent timeout") from None
    except (OSError, ValueError, TypeError, KeyError, IndexError, RecursionError, OverflowError):
        # Exception messages may contain the command, provider response or environment.
        raise RuntimeError("Invalid agent output or execution failure") from None
    finally:
        if process is not None:
            if process.returncode is None:
                with suppress(ProcessLookupError):
                    os.killpg(process.pid, signal.SIGKILL)
                process.wait()
            process.stdout.close()
