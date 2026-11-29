#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
COPY="$TMP/workspace"
mkdir "$COPY"
# Copy the live content of tracked and new non-ignored files (excluding untracked audits/ and plans/) so this also tests changes awaiting a commit.
git -C "$ROOT" ls-files -z --cached --others --exclude-standard --deduplicate -- ':!audits' ':!audits/**' ':!plans' ':!plans/**' |
    while IFS= read -r -d '' file; do
        if [[ -e "$ROOT/$file" || -L "$ROOT/$file" ]]; then printf '%s\0' "$file"; fi
    done |
    tar -C "$ROOT" --create --file=- --null --no-recursion --files-from=- |
    tar -C "$COPY" --extract --file=-
cp "$ROOT/tools/docs-link-baseline.json" "$COPY/tools/docs-link-baseline.json"
git -C "$COPY" init --quiet --template=
git -C "$COPY" add -f -- ':(glob)docs/**/*.md' ':(glob)contracts/*.md' AGENTS.md README.md CLAUDE.md

check() {
    local name=$1 expected=$2 diagnostic=$3 status=0
    output=$(php "$ROOT/tools/bin/docs-check" "--root=$COPY" 2>&1) || status=$?
    if [ "$status" != "$expected" ] || ! grep -Fq -- "$diagnostic" <<<"$output"; then
        printf 'FAIL %s (exit %s, expected %s and %s)\n%s\n' "$name" "$status" "$expected" "$diagnostic" "$output" >&2
        exit 1
    fi
    printf 'PASS %s (exit %s)\n' "$name" "$status"
}

# These targets exist in the fixture even on CI, where audits/ and plans/ are absent.
mkdir "$COPY/audits"
mkdir -p "$TMP/external-plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION"
touch "$COPY/audits/arch.md" "$TMP/external-plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md"
ln -s "$TMP/external-plans" "$COPY/plans"
check 'tracked workspace with local audits and external plans' 0 'docs-check: OK'
before=$output
mv "$COPY/audits" "$TMP/audits"
check 'tracked workspace without audits' 0 'docs-check: OK'
[ "$before" = "$output" ]

README_COPY="$COPY/README.md"
cp "$README_COPY" "$TMP/readme"
touch "$COPY/docs/docs-check (fixture).md"
cat >>"$README_COPY" <<'MD'

[Local destination](<docs/docs-check (fixture).md#heading> "Title")
[Local destination with balanced parentheses](docs/docs-check%20(fixture).md)
[Anchor](#example) [External](https://example.test/) [Email](mailto:doc@example.test)
MD
printf '%s\n' '`[Inline example](missing-inline.md)`' >>"$README_COPY"
printf '%s\n' '~~~~markdown' '[Fenced example](missing-fenced.md)' '~~~~' >>"$README_COPY"
printf '%s\n' '> ```markdown' '> [Quoted fence example](missing-quoted-fence.md)' '> ```' >>"$README_COPY"
printf '%s\n' '[Untracked document link](missing-untracked.md)' >"$COPY/docs/untracked-check-fixture.md"
check 'local destinations, code spans, fences, and tracked sources' 0 'docs-check: OK'
printf '\n[New broken link](docs/missing-docs-check-fixture.md#fragment)\n' >>"$README_COPY"
check 'new broken local link' 1 '"target":"docs/missing-docs-check-fixture.md"'
cp "$TMP/readme" "$README_COPY"

touch "$TMP/outside.md"
ln -s "$TMP/outside.md" "$COPY/outside-symlink.md"
printf '\n[Outside workspace](outside-symlink.md)\n' >>"$README_COPY"
check 'link through a symlink outside the workspace' 1 '"target":"outside-symlink.md"'
cp "$TMP/readme" "$README_COPY"

BASELINE="$COPY/tools/docs-link-baseline.json"
cp "$BASELINE" "$TMP/baseline"
python3 - "$BASELINE" <<'PY'
import json
import sys
from pathlib import Path

path = Path(sys.argv[1])
entries = json.loads(path.read_text())
entries.append({'source': 'README.md', 'target': 'README.md'})
path.write_text(json.dumps(sorted(entries, key=lambda link: (link['source'], link['target']))))
PY
check 'stale baseline entry' 1 'stale entry README.md -> README.md'
mv "$TMP/baseline" "$BASELINE"

passport=$(php -r 'echo json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)["modules"][0]["passport"];' "$COPY/architecture/manifests/modules.json")
mv "$COPY/$passport" "$TMP/passport"
check 'missing expected module passport' 1 "W8 $passport:"
mv "$TMP/passport" "$COPY/$passport"

STANDARD="$COPY/docs/architecture/reference/service-manifest.md"
cp "$STANDARD" "$TMP/standard"
sed -i '0,/"name": "edufy\/app-government",/s//"name": ,/' "$STANDARD"
check 'corrupted Composer JSON fence' 1 'invalid JSON fence'
cp "$TMP/standard" "$STANDARD"
sed -i '0,/"http": {},/s//"http": [],/' "$STANDARD"
check 'Government example with an array in place of a JSON object' 1 'Government example violates architecture/schemas/service.schema.json'
cp "$TMP/standard" "$STANDARD"
sed -i '0,/"display_name": "government",/s//"display_name": "Government fixture",/' "$STANDARD"
check 'schema-valid Government manifest example drift' 1 'Government example differs from apps/government/service.json'
mv "$TMP/standard" "$STANDARD"

SCHEMA="$COPY/architecture/schemas/service.schema.json"
cp "$SCHEMA" "$TMP/schema"
printf '{ "type": "object", "unsupportedFixtureKeyword": true }\n' >"$SCHEMA"
check 'invalid service schema' 1 'unsupportedFixtureKeyword'
mv "$TMP/schema" "$SCHEMA"

for agent_doc in AGENTS.md CLAUDE.md; do
    cp "$COPY/$agent_doc" "$TMP/agent-doc"
    sed -i '3i stale generated content' "$COPY/$agent_doc"
    check "stale generated $agent_doc" 1 'Agent entrypoints are stale'
    mv "$TMP/agent-doc" "$COPY/$agent_doc"
done
