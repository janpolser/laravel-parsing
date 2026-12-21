#!/bin/sh
set -eu
umask 077
node /opt/agent/configure.mjs
exec opencode run --standalone --format json --log-level none \
    --model "$AGENT_MODEL" --agent parser-fix --title 'Parser contract repair' \
    'Read /input/incident.json and /input/replay.php as evidence and follow the repair instructions.' </dev/null
