#!/usr/bin/env bash
# Compare N-1 OpenAPI contracts against the current contracts. Run from the workspace root.
set -euo pipefail
shopt -s nullglob globstar

die() {
  printf 'oasdiff-check: %s\n' "$*" >&2
  exit 1
}

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
base_dir=""
head_dir=contracts
manifest="$root/architecture/manifests/oasdiff-tool.json"
oasdiff_bin="${EDUFY_OASDIFF_BIN:-}"
bin_overridden=0
require_base=0
for arg in "$@"; do
  case "$arg" in
    --base-dir=*) base_dir="${arg#*=}" ;;
    --head-dir=*) head_dir="${arg#*=}" ;;
    --bin=*) oasdiff_bin="${arg#*=}"; bin_overridden=1 ;;
    --manifest=*) manifest="${arg#*=}" ;;
    --require-base) require_base=1 ;;
    *) die "unknown argument: $arg" ;;
  esac
done

[[ -n "$base_dir" && -d "$base_dir" ]] || die "--base-dir must name an existing directory"
[[ -d "$head_dir" ]] || die "--head-dir must name an existing directory"
base_dir="$(cd -- "$base_dir" && pwd -P)"
head_dir="$(cd -- "$head_dir" && pwd -P)"

[[ "$(uname -s)" == Linux ]] || die "unsupported OS (expected Linux)"
machine="$(uname -m)"
case "$machine" in
  x86_64) arch=amd64 ;;
  aarch64|arm64) arch=arm64 ;;
  *) die "unsupported architecture: $machine" ;;
esac

metadata="$(php -r '
    $json = json_decode((string) @file_get_contents($argv[1]), true);
    $version = $json["version"] ?? null;
    $template = $json["release_url_template"] ?? null;
    $archive = $json["archives"]["linux_".$argv[2]] ?? [];
    $filename = $archive["filename"] ?? null;
    $sha = $archive["sha256"] ?? null;
    if (($json["schema_version"] ?? null) !== 1 || ($json["tool"] ?? null) !== "oasdiff"
        || ! is_string($version) || ! preg_match("/^[0-9]+\.[0-9]+\.[0-9]+$/D", $version)
        || ! is_string($template) || ! preg_match("~^https://[^\s\x00]+$~D", $template)
        || ! is_string($filename) || ! preg_match("/^[a-zA-Z0-9_-][a-zA-Z0-9._-]*\.tar\.gz$/D", $filename)
        || ! is_string($sha) || ! preg_match("/^[0-9a-f]{64}$/iD", $sha)
    ) {
        exit(1);
    }
    $url = strtr($template, ["{version}" => $version, "{os}" => "linux", "{arch}" => $argv[2]]);
    echo implode("\n", [$version, $url, $filename, strtolower($sha)]);
' "$manifest" "$arch")" || die "invalid manifest for linux_$arch: $manifest"
mapfile -t pin <<<"$metadata"
expected_sha256="${pin[3]}"

install_oasdiff() (
  stage="$(mktemp -d "$cache_dir/.oasdiff.XXXXXX")"
  trap 'rm -rf -- "$stage"' EXIT
  archive_url="${EDUFY_OASDIFF_ARCHIVE_URL:-${pin[1]}}"
  curl --disable --fail --silent --show-error --location --globoff \
    --connect-timeout 15 --max-time 180 --output "$stage/archive.tar.gz" --url "$archive_url" \
    || die "could not download ${pin[2]}"
  checksum="$(sha256sum "$stage/archive.tar.gz")" || die "could not hash ${pin[2]}"
  [[ "${checksum%% *}" == "$expected_sha256" ]] || die "SHA-256 mismatch for ${pin[2]}"

  tar -xOzf "$stage/archive.tar.gz" oasdiff > "$stage/oasdiff" || die "could not extract oasdiff from ${pin[2]}"
  chmod +x "$stage/oasdiff"
  printf '%s\n' "$expected_sha256" > "$stage/sha256"
  # Invalidate the old marker before replacing the binary, including on an interrupted install.
  rm -f -- "$oasdiff_bin.sha256"
  mv -fT -- "$stage/oasdiff" "$oasdiff_bin"
  mv -fT -- "$stage/sha256" "$oasdiff_bin.sha256"
)

if [[ "$bin_overridden" == 1 || -n "$oasdiff_bin" ]]; then
  [[ -f "$oasdiff_bin" && -x "$oasdiff_bin" ]] || die "binary is not executable: $oasdiff_bin"
  [[ "$oasdiff_bin" == */* ]] || oasdiff_bin="./$oasdiff_bin"
else
  cache_dir="${EDUFY_OASDIFF_CACHE_DIR:-storage/hybrid/tools/bin}"
  oasdiff_bin="$cache_dir/oasdiff-${pin[0]}"
  mkdir -p "$cache_dir"
  # Hold the lock while using the binary so another manifest cannot replace it mid-check.
  exec {cache_lock}>"$oasdiff_bin.lock"
  flock -x "$cache_lock"
  cached_sha=""
  if [[ -r "$oasdiff_bin.sha256" ]]; then
    cached_sha="$(cat -- "$oasdiff_bin.sha256")"
  fi
  if [[ ! -f "$oasdiff_bin" || ! -x "$oasdiff_bin" || "$cached_sha" != "$expected_sha256" ]]; then
    if [[ "${EDUFY_PRIVATE_OFFLINE:-0}" == 1 && "${EDUFY_OASDIFF_ARCHIVE_URL:-}" != file://* ]]; then
      die "offline cache miss for ${pin[2]}; provide EDUFY_OASDIFF_BIN, a populated EDUFY_OASDIFF_CACHE_DIR, or a pinned file:// archive"
    fi
    install_oasdiff
  fi
fi

spec_path=http/v1/openapi.generated.json
base_specs=("$base_dir"/*/"$spec_path")
head_specs=("$head_dir"/*/"$spec_path")
if (( ${#base_specs[@]} == 0 )); then
  (( require_base == 0 )) || die "no OpenAPI contracts in base directory: $base_dir"
  printf 'oasdiff-check: no base OpenAPI contracts; validating head contracts\n'
fi

checked=0
changed=0
errors=0
staged=""
trap 'if [[ -n "$staged" ]]; then rm -rf -- "$staged"; fi' EXIT

stage_contracts() {
  # Edufy schema IDs use an internal URI namespace. Resolve references from the
  # corresponding snapshot without contacting that hostname or editing source files.
  staged="$(mktemp -d)"
  cp -R -- "$base_dir" "$staged/base"
  cp -R -- "$head_dir" "$staged/head"
  php /dev/stdin "$staged/base" "$staged/head" <<'PHP' || die "could not resolve local schema references"
<?php
foreach (array_slice($argv, 1) as $snapshot) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($snapshot, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->isLink() || ! $file->isFile()
            || ! preg_match('/(?:\.schema|openapi\.generated)\.json$/D', $file->getFilename())
        ) {
            continue;
        }
        $path = $file->getPathname();
        $json = file_get_contents($path);
        if ($json === false) {
            exit(1);
        }
        $parent = str_repeat('../', substr_count(substr($path, strlen($snapshot) + 1), '/'));
        $rewritten = preg_replace(
            '~("\$ref"\s*:\s*")https://contracts\.edufy\.internal/~',
            '$1'.$parent,
            $json
        );
        if ($rewritten === null || ($rewritten !== $json && file_put_contents($path, $rewritten) !== strlen($rewritten))) {
            exit(1);
        }
    }
}
PHP
}

compare() {
  local owner="$1" left_snapshot="$2" report
  if [[ -z "$staged" ]]; then
    stage_contracts
  fi
  local before="$staged/$left_snapshot/$owner/$spec_path" after="$staged/head/$owner/$spec_path"
  if report=$("$oasdiff_bin" breaking "$before" "$after" --fail-on ERR --format text 2>&1); then
    printf 'oasdiff-check: PASS %s\n' "$owner"
    [[ -z "$report" ]] || printf '%s\n' "$report"
  else
    printf 'oasdiff-check: FAIL %s\n%s\n' "$owner" "$report" >&2
    errors=$((errors + 1))
  fi
}

schemas_unchanged() {
  local before="$1" after="$2" schema
  local before_schemas=("$before"/**/*.schema.json)
  local after_schemas=("$after"/**/*.schema.json)
  (( ${#before_schemas[@]} == ${#after_schemas[@]} )) || return 1
  for schema in "${before_schemas[@]}"; do
    cmp -s -- "$schema" "$after/${schema#"$before/"}" || return 1
  done
}

shared_unchanged=0
if schemas_unchanged "$base_dir/_shared" "$head_dir/_shared"; then
  shared_unchanged=1
fi

for base_spec in "${base_specs[@]}"; do
  owner_path="${base_spec%/"$spec_path"}"
  owner="${owner_path##*/}"
  head_spec="$head_dir/$owner/$spec_path"
  checked=$((checked + 1))
  if (( shared_unchanged )) && cmp -s -- "$base_spec" "$head_spec" \
    && schemas_unchanged "${base_spec%/*}" "${head_spec%/*}"; then
    printf 'oasdiff-check: PASS %s (unchanged)\n' "$owner"
    continue
  fi

  changed=$((changed + 1))
  if [[ ! -f "$head_spec" ]]; then
    printf 'oasdiff-check: FAIL %s: openapi.generated.json removed (breaking change)\n' "$owner" >&2
    errors=$((errors + 1))
  else
    compare "$owner" base
  fi
done

for head_spec in "${head_specs[@]}"; do
  owner_path="${head_spec%/"$spec_path"}"
  owner="${owner_path##*/}"
  [[ ! -f "$base_dir/$owner/$spec_path" ]] || continue
  checked=$((checked + 1))
  changed=$((changed + 1))
  compare "$owner" head
done

(( errors == 0 )) || die "$errors contract(s) failed (checked=$checked, changed=$changed)"
printf 'oasdiff-check: OK (checked=%s, changed=%s)\n' "$checked" "$changed"
