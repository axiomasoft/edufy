#!/usr/bin/env bash
# Gate before EVERY commit (STRATEGY §4):
#  1. workspace check + pint + contracts compat (ci-local steps) + php -l of changed PHP files;
#  2. filtered integration tests of every touched module: registry/boot/provider tests + the changed test files
#     (a registry-load breakage fails every test of the module, so a small filter catches it). Touched packages/*
#     add the Platform and Moderation registry/boot filters. Runs through par-suites (snapshot, own groups).
# Changes = HEAD vs @{push} + working tree. Exit 1 on any FAIL.
set -u
cd "$(dirname "$0")/../.."
php tools/bin/workspace manifest --write >/dev/null 2>&1
out=$(CI_ONLY='^(workspace/check|quality/pint|contracts/compat)$' helper/tools/ci-local.sh static 2>&1)
echo "$out" | grep '^CI '
rc=0; echo "$out" | grep -q '^CI .*: FAIL' && rc=1
changed=$( { git diff --name-only '@{push}' 2>/dev/null; git diff --name-only HEAD; git ls-files --others --exclude-standard; } | sort -u)
# Compile-time fatals (e.g. a static property in a readonly class, gdet2) only surface when a test loads the class:
# lint every changed PHP file so they cannot pass a narrow test filter.
lint=0
for f in $(echo "$changed" | grep '\.php$'); do
  [ -f "$f" ] || continue
  php -l "$f" >/dev/null 2>&1 || { echo "CI php/lint: FAIL $f"; php -l "$f" 2>&1 | head -2; lint=1; }
done
[ $lint = 0 ] && echo "CI php/lint: OK" || rc=1
declare -A filt
# Class-name filters (method-name matches like DomainEventsTest::test_registry_* pull in owner-runtime fixtures that
# only the full service runner provides).
base='EventRegistryIntegrityTest|PlatformCoreTest|ServiceProviderTest|BootTest'
while read -r f; do
  case "$f" in
    modules/*/*/*) IFS=/ read -r _ svc mod rest <<<"$f"; k="$svc:$mod"; filt[$k]=${filt[$k]:-$base}
      [[ "$f" == */tests/*Test.php ]] && filt[$k]+="|$(basename "$f" .php)";;
    packages/*) filt[platform:Platform]=${filt[platform:Platform]:-$base}; filt[moderation:Moderation]=${filt[moderation:Moderation]:-$base|PolicySnapshotInvariantsTest};;
  esac
done <<<"$changed"
specs=(); for k in "${!filt[@]}"; do [ -d "apps/${k%%:*}" ] && specs+=("$k:integration:${filt[$k]}"); done
if [ ${#specs[@]} -gt 0 ]; then
  res=$(helper/tools/par-suites.sh precommit "${specs[@]}" 2>&1 | grep '^RESULT')
  echo "$res" | cut -c1-200
  echo "$res" | grep -Ev ' rc=(0|3) ' | grep -q . && rc=1
fi
exit $rc
