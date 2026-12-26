#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
COPY="$TMP/workspace"
mkdir "$COPY"
# Exercise tracked plans without copying local drafts or following workspace links.
{
    git -C "$ROOT" ls-files -z --cached --others --exclude-standard --deduplicate -- \
        ':!audits' ':!audits/**' ':!plans' ':!plans/**' ':(exclude,glob)**/vendor/**'
    git -C "$ROOT" ls-files -z -- plans
} |
    while IFS= read -r -d '' file; do
        if [[ -e "$ROOT/$file" || -L "$ROOT/$file" ]]; then printf '%s\0' "$file"; fi
    done |
    tar -C "$ROOT" --create --file=- --null --no-recursion --files-from=- |
    tar -C "$COPY" --extract --file=-
cp "$ROOT/tools/docs-link-baseline.json" "$COPY/tools/docs-link-baseline.json"
git -C "$COPY" init --quiet --template=
if [[ ${EDUFY_DOCS_CHECK_SYNC_COPY:-0} == 1 ]]; then
    bash "$COPY/scripts/build-agent-docs.sh"
    printf 'Generated AGENTS.md in fixture (%s bytes)\n' "$(wc -c < "$COPY/AGENTS.md")"
fi
# Place drafts in the fixture before building its index, as with copied local files.
drafts=$(mktemp -d "$COPY/docs/ai/docs-check-drafts.XXXXXX")
printf '%s\n' 'php8.4 artisan test' >"$drafts/draft.txt"
printf '%s\n' 'php8.4 artisan test' '[Broken draft link](missing.md)' >"$drafts/draft.md"
git -C "$COPY" add -f -- ':(glob)docs/**/*.md' ':(exclude)docs/ai/**' ':(glob)contracts/*.md' AGENTS.md README.md CLAUDE.md
for guidance in .claude .ai/guidelines docs/ai plans; do
    if [[ -d "$COPY/$guidance" ]]; then
        git -C "$ROOT" ls-files -z -- "$guidance" |
            while IFS= read -r -d '' file; do
                if [[ -e "$COPY/$file" || -L "$COPY/$file" ]]; then printf '%s\0' "$file"; fi
            done |
            git -C "$COPY" add -f --pathspec-from-file=- --pathspec-file-nul
    fi
done

check() {
    local name=$1 expected=$2 diagnostic=$3 status=0
    output=$(php "$ROOT/tools/bin/docs-check" "--root=$COPY" 2>&1) || status=$?
    if [ "$status" != "$expected" ] || ! grep -Fq -- "$diagnostic" <<<"$output"; then
        printf 'FAIL %s (exit %s, expected %s and %s)\n%s\n' "$name" "$status" "$expected" "$diagnostic" "$output" >&2
        exit 1
    fi
    printf 'PASS %s (exit %s)\n' "$name" "$status"
}

mkdir -p "$COPY/audits" "$COPY/plans" "$TMP/external-plans"
touch "$COPY/audits/arch.md" "$TMP/external-plans/validation-map.md"
ln -s "$TMP/external-plans" "$COPY/plans/external"
check 'untracked docs/ai drafts are ignored' 0 'docs-check: OK'
rm "$drafts/draft.txt" "$drafts/draft.md"
rmdir "$drafts"
check 'tracked workspace with a local audit and external plans' 0 'docs-check: OK'
before=$output
mv "$COPY/audits" "$TMP/audits"
check 'tracked workspace without the local audit' 0 'docs-check: OK'
[ "$before" = "$output" ]

README_COPY="$COPY/README.md"
cp "$README_COPY" "$TMP/readme"
printf '\n[Plan](plans/fixture.md)\n' >>"$README_COPY"
printf '# Plan\n' >"$COPY/plans/fixture.md"
check 'untracked plan cannot satisfy a link' 1 '"target":"plans/fixture.md"'
git -C "$COPY" add -- plans/fixture.md
check 'tracked plan resolves' 0 'docs-check: OK'
printf '\n[External](external/validation-map.md)\n' >>"$COPY/plans/fixture.md"
check 'tracked plan cannot depend on an external folder' 1 '"target":"external/validation-map.md"'
printf '\n[Stale](missing.md)\n' >"$COPY/plans/fixture.md"
check 'broken link in tracked plan' 1 '"target":"missing.md"'
printf '# Plan\n' >"$COPY/plans/fixture.md"
cp "$TMP/readme" "$README_COPY"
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

check_drift() {
    local path=$1 sample=$2 kind=$3
    cp "$COPY/$path" "$TMP/drift-original"
    printf '\n%s\n' "$sample" >>"$COPY/$path"
    check "$path rejects $kind" 1 "agent drift ($kind)"
    mv "$TMP/drift-original" "$COPY/$path"
}

check_drift .claude/rules/tests.md 'php8.4 artisan test' php8_4
check_drift .ai/guidelines/agent-entrypoint.md 'php artisan test' root_artisan_test
check_drift .claude/agents/edufy-slice-builder.md 'app/Actions/Foo' legacy_app_actions
check_drift .claude/workflows/edufy-dev-loop.js '// /home/tester/edufy' hardcoded_host_path
check_drift .claude/rules/edufy-reviewer-overrides.md 'NEVER use /home/tester/edufy' hardcoded_host_path
check_drift .claude/rules/edufy-reviewer-overrides.md 'Use php8.4' php8_4
check_drift docs/ai/working-with-agents/module-context.md 'Modules/Journal/Models/Mark.php' legacy_modules_path

ALLOWLIST="$COPY/.claude/rules/edufy-reviewer-overrides.md"
cp "$ALLOWLIST" "$TMP/drift-original"
printf '\n%s\n' 'Никогда не запускайте php8.4 artisan test.' >>"$ALLOWLIST"
check 'explicit prohibition in the allowlist' 0 'docs-check: OK'
mv "$TMP/drift-original" "$ALLOWLIST"

printf '%s\n' 'php8.4 artisan test' >"$COPY/.claude/settings.local.json"
check 'untracked local agent settings' 0 'docs-check: OK'
rm "$COPY/.claude/settings.local.json"

AGENTS_COPY="$COPY/AGENTS.md"
cp "$AGENTS_COPY" "$TMP/agent-doc"
sed -i "3i $(printf '%3584s' '' | tr ' ' x)" "$AGENTS_COPY"
check 'oversized AGENTS.md' 1 'docs-check: AGENTS.md exceeds L0 budget of 3584 bytes'
mv "$TMP/agent-doc" "$AGENTS_COPY"

SOURCE_COPY="$COPY/.ai/guidelines/agent-entrypoint.md"
cp "$SOURCE_COPY" "$TMP/entrypoint"
padding=$((3584 - $(wc -c < "$SOURCE_COPY") - 1))
printf '%*s\n' "$padding" '' >>"$SOURCE_COPY"
check 'generated header and boundary count toward the L0 budget' 1 'Generated AGENTS.md exceeds L0 budget of 3584 bytes'
mv "$TMP/entrypoint" "$SOURCE_COPY"
check 'restored workspace' 0 'docs-check: OK'
