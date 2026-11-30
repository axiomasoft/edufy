#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."
BASE_REV=
OWNER=
ALLOW_ZERO_EVENTS=false
OUT_FILE=storage/hybrid/packs-int/contracts-compat.json
META_OUT=
for arg in "$@"; do
  case "$arg" in
    --allow-zero-events) ALLOW_ZERO_EVENTS=true ;;
    --owner=*) OWNER=${arg#*=}
      [[ $OWNER =~ ^[a-z][a-z0-9]*$ ]] || exit 64 ;;
    --out=*) OUT_FILE=${arg#*=} ;;
    --meta-out=*) META_OUT=${arg#*=} ;;
    --*|'') exit 64 ;;
    *) [[ -z $BASE_REV ]] || exit 64
       BASE_REV=$arg ;;
  esac
done
[[ $ALLOW_ZERO_EVENTS == false || -n $OWNER ]] || exit 64
BASE_REV=${BASE_REV:-${EDUFY_BASE_SHA:?EDUFY_BASE_SHA must name the committed plan baseline}}
RESOLVED_BASE_SHA=$(git rev-parse --verify --end-of-options "${BASE_REV}^{commit}")
META_OUT=${META_OUT:-$(dirname "$OUT_FILE")/compat-meta.json}
[[ -n $OUT_FILE && $(realpath -m "$OUT_FILE") != "$(realpath -m "$META_OUT")" ]] || exit 64
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/base" "$(dirname "$OUT_FILE")" "$(dirname "$META_OUT")"
git archive "$RESOLVED_BASE_SHA" contracts/ | tar -x -C "$TMP/base" || exit 2
if [[ ! -d $TMP/base/contracts/_shared ]]; then
  echo "Missing contracts/_shared in $RESOLVED_BASE_SHA" >&2
  exit 2
fi
if [[ -n $OWNER ]]; then
  # compat walks the owners in its base directory. Keep the full current catalog for cutover targets.
  [[ -d $TMP/base/contracts/$OWNER ]] || { echo "Missing base owner $OWNER" >&2; exit 2; }
  for dir in "$TMP/base/contracts"/*/; do
    case "$(basename "$dir")" in
      _shared|"$OWNER") ;;
      *) rm -r "$dir" ;;
    esac
  done
fi

status=0
php tools/bin/contracts compat --base-dir="$TMP/base/contracts" > "$OUT_FILE" || status=$?
jq -n --arg sha "$RESOLVED_BASE_SHA" --arg rev "$BASE_REV" --arg report "$OUT_FILE" \
  '{edufy_base_sha:$sha, base_rev:$rev, report:$report, recorded_at:(now|todateiso8601)}' > "$META_OUT"
(( status == 0 )) || exit "$status"
# An explicitly selected owner may have operations but no events in the pinned tree.
if [[ $ALLOW_ZERO_EVENTS == true ]] && ! compgen -G "$TMP/base/contracts/$OWNER/events/*/v*.schema.json" > /dev/null; then
  jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events == 0) and (.compared_events == 0) and (.breaking == 0) and (.errors == 0)' "$OUT_FILE"
  exit
fi
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' "$OUT_FILE"
