#!/usr/bin/env bash
set -euo pipefail

# Fail-closed PHP-FPM reuse gate aligned with FlexCRM (ADR-N36 / S10).
# Defaults to strict-1 (pm.max_requests=1). Enabling qualified-reuse requires a verified receipt.
PROFILE="${FPM_POOL_PROFILE:-strict-1}"
RECEIPT="${FPM_QUALIFICATION_RECEIPT:-/etc/edufy/fpm-qualification.json}"
TMPL="/etc/edufy/fpm-pool.conf.tmpl"
OUT="/tmp/php-fpm-pool.conf"

export PHP_FPM_PM_MAX_CHILDREN="${PHP_FPM_PM_MAX_CHILDREN:-2}"

case "$PROFILE" in
  strict-1)
    export PHP_FPM_PM_MAX_REQUESTS=1
    ;;
  qualified-reuse)
    if [ ! -f "$RECEIPT" ]; then
      echo "fpm-entrypoint: qualified-reuse refused; missing receipt $RECEIPT" >&2
      exit 78
    fi
    python3 - "$RECEIPT" <<'PY'
import json, sys
with open(sys.argv[1], "r", encoding="utf-8") as fh:
    r = json.load(fh)
if not (r.get("stage_a_passed") and r.get("stage_b_passed")):
    print("fpm-entrypoint: qualified-reuse refused; incomplete qualification stages", file=sys.stderr)
    sys.exit(78)
PY
    export PHP_FPM_PM_MAX_REQUESTS=$(( 950 + RANDOM % 101 ))
    ;;
  *)
    echo "fpm-entrypoint: unknown FPM_POOL_PROFILE=$PROFILE" >&2
    exit 78
    ;;
esac

envsubst '${PHP_FPM_PM_MAX_CHILDREN} ${PHP_FPM_PM_MAX_REQUESTS}' < "$TMPL" > "$OUT"
php-fpm -y "$OUT" -tt
exec php-fpm -y "$OUT"
