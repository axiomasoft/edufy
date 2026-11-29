#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SOURCE="$ROOT/.ai/guidelines/agent-entrypoint.md"
MAX_BYTES=2048
MODE="${1:-write}"

[ -f "$SOURCE" ] || { echo "Missing source: $SOURCE" >&2; exit 1; }
bytes="$(wc -c < "$SOURCE")"
[ "$bytes" -le "$MAX_BYTES" ] || {
    echo "Entrypoint is too large: $bytes > $MAX_BYTES bytes" >&2
    exit 1
}

case "$MODE" in
    write|--check) ;;
    *)
        echo "Usage: $0 [--check]" >&2
        exit 2
        ;;
esac

python3 - "$ROOT" "$MODE" "$MAX_BYTES" <<'PY'
import hashlib
import re
import sys
from pathlib import Path

root = Path(sys.argv[1])
mode = sys.argv[2]
max_bytes = int(sys.argv[3])
guidelines = root / '.ai/guidelines'
header = '<!-- generated from .ai/guidelines/agent-entrypoint.md by scripts/build-agent-docs.sh -->\n\n'
boundary = '<!-- edufy:agent-entrypoint:end -->\n'
hub_start = '<!-- swissknifeman:hub:start -->'
hub_end = '<!-- swissknifeman:hub:end -->'
health_end = '<!-- /maind:healthcheck -->'


def read(path):
    return path.read_bytes().decode('utf-8')


def suffix(path, source):
    if not path.exists():
        return ''
    text = read(path)
    if text.count(boundary) == 1:
        return text.split(boundary, 1)[1]
    if boundary in text or not text.startswith(header):
        raise ValueError(f'{path.name}: invalid generated boundary')
    # Migrate the old unbounded body once. Its final bullet is unchanged by
    # the domain-label cleanup. Refuse an ambiguous boundary rather than drop text.
    legacy_end = '- ' + source.rstrip('\n').rsplit('\n- ', 1)[-1] + '\n'
    if text.count(legacy_end) != 1:
        raise ValueError(f'{path.name}: cannot locate legacy generated boundary')
    return text.split(legacy_end, 1)[1]


def managed_sections(text, health_template):
    hub = re.search(re.escape(hub_start) + r'\n(.+?)\n' + re.escape(hub_end), text, re.S)
    health = re.search(
        r'<!-- maind:healthcheck hash=([a-f0-9]{12}) '
        r'\(managed by maind — do not edit manually\) -->\n(.+?)\n'
        + re.escape(health_end), text, re.S)
    # Count broad marker prefixes too: truncated, duplicate and nested blocks
    # must not be mistaken for absent sections and silently bootstrapped.
    if text.count('<!-- swissknifeman:hub') != (2 if hub else 0):
        raise ValueError('malformed SwissKnifeMan hub section')
    if (text.count('<!-- maind:healthcheck') != (1 if health else 0)
            or text.count('<!-- /maind:healthcheck') != (1 if health else 0)):
        raise ValueError('malformed mAInd health section')
    if hub and not hub[1].strip():
        raise ValueError('empty SwissKnifeMan hub section')
    if health:
        if not health[2].strip() or health[2] != health[2].rstrip():
            raise ValueError('empty or untrimmed mAInd health content')
        # aicore.util.block hashes the RAW template, but emits content.rstrip().
        # The rendered body cannot recover arbitrary discarded whitespace.
        # Bind the one raw template we possess to its hash; other well-formed
        # hashes are native-owner metadata, not locally verifiable checksums.
        # Native upsert detects their drift using its own current raw template.
        # --check validates structure/preservation, not native-owner freshness.
        digest = hashlib.sha256(health_template.encode('utf-8')).hexdigest()[:12]
        if health[1] == digest and health[2] != health_template.rstrip():
            raise ValueError('mAInd health content differs from its bootstrap hash')
    if hub and health and max(hub.start(), health.start()) < min(hub.end(), health.end()):
        raise ValueError('overlapping managed sections')
    return hub, health


try:
    source = read(guidelines / 'agent-entrypoint.md')
    hub_body = read(guidelines / 'claude-hub.md')
    health_body = read(guidelines / 'claude-memory.md')
    if not hub_body.strip() or not health_body.strip():
        raise ValueError('empty managed-section bootstrap source')
    # These sources restore missing guidance only. Native owners retain all
    # existing content and metadata; their registry/hash is never compared to a
    # frozen copy here. Do not invoke setup/sync or change integration settings.
    hub_default = f'{hub_start}\n{hub_body.rstrip()}\n{hub_end}\n'
    digest = hashlib.sha256(health_body.encode('utf-8')).hexdigest()[:12]
    health_default = (
        f'<!-- maind:healthcheck hash={digest} (managed by maind — do not edit manually) -->\n'
        f'{health_body.rstrip()}\n{health_end}\n')
    managed_sections(hub_default + health_default, health_body)
    expected = {}
    for name in ('CLAUDE.md', 'AGENTS.md'):
        path = root / name
        tail = suffix(path, source)
        hub, health = managed_sections(tail, health_body)
        if name == 'CLAUDE.md':
            for present, default in ((hub, hub_default), (health, health_default)):
                if present is None:
                    tail += ('' if tail.endswith('\n\n') else '\n') + default
        expected[path] = header + source + boundary + tail
    agents_bytes = len(expected[root / 'AGENTS.md'].encode('utf-8'))
    if agents_bytes > max_bytes:
        raise ValueError(f'Generated AGENTS.md exceeds L0 budget of {max_bytes} bytes ({agents_bytes} bytes)')
    if mode == '--check':
        if any(not p.exists() or read(p) != text for p, text in expected.items()):
            raise ValueError('Agent entrypoints are stale; run bash scripts/build-agent-docs.sh')
    else:
        # Validate both views before writing either one.
        for path, text in expected.items():
            path.write_bytes(text.encode('utf-8'))
except (OSError, ValueError) as error:
    print(error, file=sys.stderr)
    sys.exit(1)
PY
