#!/usr/bin/env bash
# Focused receipt regression with fake scenarios; no vendor, Docker or database needed.
set -euo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
mkdir -p "$root/storage/hybrid/F06"
tmp=$(mktemp -d "$root/storage/hybrid/F06/release-receipts.XXXXXX")
trap 'rm -rf "$tmp"' EXIT
export RECEIPT_PATHS="$tmp/paths"

cat >"$tmp/scenario.sh" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
receipt=$1
# tools/bin/test claims this directory exclusively and refuses to overwrite it.
mkdir "$receipt.raw"
printf '%s\n' "$receipt" >>"$RECEIPT_PATHS"
mapfile -t receipts <"$RECEIPT_PATHS"
for previous in "${receipts[@]}"; do
  [[ -d "$previous.raw" ]]
  if [[ "$previous" != "$receipt" ]]; then
    [[ -s "$previous" && -s "$previous.raw/receipt.json" ]]
  fi
done
printf '%s\n' '{"status":"passed","tests":1,"failed":0,"skipped":0}' >"$receipt"
cp "$receipt" "$receipt.raw/receipt.json"
SH

php -r '
    $scenarios = [];
    foreach (["first", "second"] as $name) {
        $scenarios[] = ["scenario" => $name, "selector" => "FakeTest", "disposition" => "mapped",
            "path" => $argv[1]."/scenario.sh",
            "command" => "bash ".escapeshellarg($argv[1]."/scenario.sh")." {receipt}"];
    }
    file_put_contents($argv[1]."/inventory.json", json_encode(["contours" => [
        ["contour" => "01", "scenarios" => $scenarios],
    ]], JSON_THROW_ON_ERROR));
' "$tmp"

rc=0
TMPDIR="$tmp" bash "$root/tools/tests/release-acceptance.sh" "$tmp/inventory.json" >"$tmp/run.log" 2>&1 || rc=$?
cat "$tmp/run.log"
[[ "$rc" = 0 ]]
grep -Fqx 'release-acceptance: scenarios=2 failed=0' "$tmp/run.log"
mapfile -t receipts <"$RECEIPT_PATHS"
[[ ${#receipts[@]} = 2 && "${receipts[0]}" != "${receipts[1]}" ]]
printf 'release acceptance receipts: PASS (2 isolated scenarios retain raw receipts)\n'
