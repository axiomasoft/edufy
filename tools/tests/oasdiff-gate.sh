#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
manifest="$root/architecture/manifests/oasdiff-tool.json"
wrapper="$root/tools/bin/lib/oasdiff-check.sh"
tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT

version=$(php -r '
    $manifest = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    $version = $manifest["version"] ?? "";
    if (($manifest["schema_version"] ?? null) !== 1 || ($manifest["tool"] ?? null) !== "oasdiff"
        || ! preg_match("/^[0-9]+\.[0-9]+\.[0-9]+$/D", $version)
        || ($manifest["release_url_template"] ?? null) !== "https://github.com/oasdiff/oasdiff/releases/download/v{version}/oasdiff_{version}_{os}_{arch}.tar.gz"
    ) {
        exit(1);
    }
    foreach (["linux_amd64", "linux_arm64"] as $platform) {
        $archive = $manifest["archives"][$platform] ?? [];
        $sha = $archive["sha256"] ?? "";
        if (($archive["filename"] ?? null) !== "oasdiff_{$version}_{$platform}.tar.gz"
            || ! preg_match("/^[0-9a-f]{64}$/D", $sha) || $sha === str_repeat($sha[0], 64)
        ) {
            exit(1);
        }
    }
    echo $version;
' "$manifest")
printf 'PASS pinned manifest (oasdiff %s, linux_amd64 and linux_arm64)\n' "$version"

# Run from a temporary workspace so installs and all contract mutations are disposable.
cd "$tmp"
unset EDUFY_OASDIFF_BIN
cp -R "$root/contracts" base
cp -R "$root/contracts" head
mkdir empty

run_check() {
  local label="$1" expected="$2" pattern="$3" rc=0
  shift 3
  bash "$wrapper" --base-dir=base --head-dir=head "$@" > output.log 2>&1 || rc=$?
  cat output.log
  if [[ "$rc" != "$expected" ]] || ! grep -Eq -- "$pattern" output.log; then
    printf 'FAIL %s (exit %s, expected %s and %s)\n' "$label" "$rc" "$expected" "$pattern" >&2
    exit 1
  fi
  printf 'PASS %s (exit %s)\n' "$label" "$rc"
}

EDUFY_PRIVATE_OFFLINE=1 EDUFY_OASDIFF_CACHE_DIR="$tmp/offline-empty" EDUFY_OASDIFF_ARCHIVE_URL= \
  run_check "offline cache miss has a local remedy" 1 'offline cache miss'

spec=http/v1/openapi.generated.json
school="head/school/$spec"
run_check "all baseline contracts unchanged" 0 '^oasdiff-check: OK \(checked=12, changed=0\)$'

printf '#!/bin/bash\nexit 99\n' > fail-if-called
chmod +x fail-if-called
run_check "unchanged fast path avoids running the analyzer" 0 '^oasdiff-check: PASS school \(unchanged\)$' --bin=./fail-if-called

php -r '
    $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
    $j->paths->{"/internal/v1/wire/school.additive.probe"} = [
        "post" => [
            "operationId" => "school.additive.probe",
            "responses" => ["204" => ["description" => "Probe accepted"]],
        ],
    ];
    file_put_contents($argv[1], json_encode($j, JSON_THROW_ON_ERROR));
' "$school"
EDUFY_OASDIFF_ARCHIVE_URL="file://$tmp/missing" \
  run_check "additive operation succeeds with the cached analyzer" 0 '^oasdiff-check: OK \(checked=12, changed=1\)$'

removed_path=/internal/v1/actor-context/resolve
php -r '
    $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
    if (! isset($j->paths->{$argv[2]})) {
        exit(1);
    }
    unset($j->paths->{$argv[2]});
    file_put_contents($argv[1], json_encode($j, JSON_THROW_ON_ERROR));
' "$school" "$removed_path"
run_check "removed operation is breaking" 1 '^oasdiff-check: FAIL school$'
grep -Fq "$removed_path" output.log

cp "base/school/$spec" "$school"
schema=school/http/v1/actor-context.resolve.response.schema.json
php -r '
    $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
    $actor = $j->properties->data->properties->result->properties->actor_id;
    $actor->type = "integer";
    unset($actor->format);
    file_put_contents($argv[1], json_encode($j, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
' "head/$schema"
run_check "changed response schema alone is breaking" 1 '^oasdiff-check: FAIL school$'
grep -Fq "$removed_path" output.log
grep -Fq 'actor_id' output.log
cp "base/$schema" "head/$schema"

schema=_shared/error.schema.json
php -r '
    $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
    $j->properties->retryable->type = "string";
    file_put_contents($argv[1], json_encode($j, JSON_THROW_ON_ERROR));
' "head/$schema"
run_check "changed shared error schema alone is breaking" 1 '^oasdiff-check: FAIL school$'
grep -Fq 'retryable' output.log
cp "base/$schema" "head/$schema"

rm -- "$school"
run_check "removed owner contract is breaking" 1 '^oasdiff-check: FAIL school: openapi.generated.json removed \(breaking change\)$'
cp "base/school/$spec" "$school"

php -r '
    $j = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    foreach ($j["archives"] as &$archive) {
        $archive["sha256"] = str_repeat("a", 64);
    }
    echo json_encode($j, JSON_THROW_ON_ERROR);
' "$manifest" > bad-checksum.json
printf 'not the pinned archive\n' > dummy.tar.gz
(
  mkdir cold-cache
  cd cold-cache
  EDUFY_OASDIFF_ARCHIVE_URL="file://$tmp/dummy.tar.gz" \
    run_check "bad archive checksum with a cold cache" 1 'SHA-256 mismatch' \
      --base-dir="$tmp/base" --head-dir="$tmp/head" --manifest="$tmp/bad-checksum.json"
)
EDUFY_OASDIFF_ARCHIVE_URL="file://$tmp/dummy.tar.gz" \
  run_check "bad archive checksum with a stale cache marker" 1 'SHA-256 mismatch' --manifest=bad-checksum.json
run_check "explicit analyzer unavailable" 1 'binary is not executable' --bin="$tmp/no-oasdiff"

run_check "empty base validates the head contracts" 0 '^oasdiff-check: no base OpenAPI contracts' --base-dir=empty
run_check "required base cannot be empty" 1 '^oasdiff-check: no OpenAPI contracts in base directory:' --base-dir=empty --require-base
mkdir -p "head/new-owner/$(dirname "$spec")"
printf 'invalid OpenAPI\n' > "head/new-owner/$spec"
run_check "invalid head-only owner contract is rejected" 1 '^oasdiff-check: FAIL new-owner$'

printf 'oasdiff-gate: OK\n'
