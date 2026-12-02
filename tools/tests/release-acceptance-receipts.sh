#!/usr/bin/env bash
# Focused receipt regression with fake scenarios; no vendor, Docker or database needed.
set -euo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
mkdir -p "$root/storage/hybrid/F06"
tmp=$(mktemp -d "$root/storage/hybrid/F06/release-receipts.XXXXXX")
trap 'rm -rf "$tmp"' EXIT
export RECEIPT_PATHS="$tmp/paths"
export RECEIPT_REVISION
RECEIPT_REVISION=$(git -C "$root" rev-parse HEAD)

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
php -r '
    echo json_encode([
        "status" => "passed", "tests" => 1, "passed" => 1, "failed" => 0, "errors" => 0, "skipped" => 0,
        "binding_mode" => "double", "synthetic_edges" => ["fake_drivers:all"],
        "receipt_binding" => [
            "git_commit" => getenv("RECEIPT_REVISION"), "dirty_tree" => false,
            "input_digest_sha256" => str_repeat("a", 64), "junit_sha256" => str_repeat("b", 64),
            "derived_by" => "tools/bin/test",
        ],
    ], JSON_THROW_ON_ERROR), "\n";
' >"$receipt"
cp "$receipt" "$receipt.raw/receipt.json"
SH

php -r '
    $scenarios = [];
    foreach (["first", "second"] as $name) {
        $scenarios[] = ["scenario" => $name, "selector" => "FakeTest", "disposition" => "mapped",
            "path" => $argv[1]."/scenario.sh", "required_binding_mode" => "double",
            "command" => "bash ".escapeshellarg($argv[1]."/scenario.sh")." {receipt}"];
    }
    file_put_contents($argv[1]."/inventory.json", json_encode(["contours" => [
        ["contour" => "01", "scenarios" => $scenarios],
    ]], JSON_THROW_ON_ERROR));
' "$tmp"

rc=0
TMPDIR="$tmp" bash "$root/tools/tests/release-acceptance.sh" --receipts-dir="$tmp/retained" "$tmp/inventory.json" >"$tmp/run.log" 2>&1 || rc=$?
cat "$tmp/run.log"
[[ "$rc" = 0 ]]
grep -Fqx 'release-acceptance: scenarios=2 failed=0' "$tmp/run.log"
mapfile -t receipts <"$RECEIPT_PATHS"
[[ ${#receipts[@]} = 2 && "${receipts[0]}" != "${receipts[1]}" ]]
php -r '
    require $argv[1]."/tools/bin/lib/probe-results.php";
    foreach (array_slice($argv, 2) as $path) {
        $receipt = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        EdufyTools\Probe\validateBindingEvidence($receipt, "double", [], getenv("RECEIPT_REVISION"));
        try {
            EdufyTools\Probe\validateBindingEvidence($receipt, "live");
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), "does not satisfy")) {
                continue;
            }
            throw $e;
        }
        throw new RuntimeException("double receipt qualified for live admission");
    }
' "$root" "${receipts[@]}"
# The release runner must fail the scenario when the receipt uses a test double
# for a live binding required by the inventory.
php -r '
    $inventory = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    $inventory["contours"][0]["scenarios"][0]["required_binding_mode"] = "live";
    file_put_contents($argv[2], json_encode($inventory, JSON_THROW_ON_ERROR));
' "$tmp/inventory.json" "$tmp/live.json"
if TEST_RUN_ID=unsatisfied TMPDIR="$tmp" bash "$root/tools/tests/release-acceptance.sh" --receipts-dir="$tmp/retained" "$tmp/live.json" >"$tmp/live.log" 2>&1; then
    echo 'release runner accepted a double as a live binding' >&2
    exit 1
fi
grep -Fqx 'verdict FAIL 01 first :: binding-evidence' "$tmp/live.log"
grep -Fqx 'release-acceptance: scenarios=2 failed=1' "$tmp/live.log"
printf 'release acceptance receipts: PASS (2 isolated scenarios retain raw receipts)\n'
