#!/usr/bin/env bash
# Standard §4: the version/reference of internal path packages must not depend on the Git branch.
# Re-resolves apps/<service> in a disposable copy (under storage/, ignored) that is (a) a Git repository on another
# branch name and (b) not a Git repository, and compares name/version/dist.reference of every locked package with the
# committed lock. Needs git on the caller; Composer runs as $COMPOSER_CMD from the repository root with relative paths
# (default: composer; e.g. the tools container:
#   COMPOSER_CMD="docker compose -f docker/compose.tools.yaml -p <p> run --rm --entrypoint composer tools").
# Never touches the repository's branches.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
SERVICE="${1:-government}"
command -v git >/dev/null || { echo "FAIL git is required (branch case cannot be proven without it)"; exit 2; }
REL="storage/hybrid/lockcheck-$$"
trap 'rm -rf "$ROOT/$REL"' EXIT
summary() { php -r '$l=json_decode(file_get_contents($argv[1]),true); $o=[]; foreach (array_merge($l["packages"],$l["packages-dev"]) as $p) { $o[]=$p["name"]." ".$p["version"]." ".($p["dist"]["reference"]??"-"); } sort($o); echo implode("\n",$o),"\n";' "$1"; }
rc=0
for mode in other-branch no-git; do
  d="$REL/$mode"; mkdir -p "$d/apps"
  cp -r packages modules "$d/"; cp -r "apps/$SERVICE" "$d/apps/"; rm -rf "$d/apps/$SERVICE/vendor"
  mkdir -p "$d/.private"
  for p in .private/*; do
    [ -d "$p/packages" ] && { mkdir -p "$d/.private/$(basename "$p")/packages"; cp -r "$p"/packages/* "$d/.private/$(basename "$p")/packages/"; }
    [ -d "$p/php" ] && cp -r "$p/php" "$d/.private/$(basename "$p")/php"
  done
  if [ "$mode" = other-branch ]; then
    branch="feature/not-main-$RANDOM"
    git -C "$d" init -q -b "$branch" && git -C "$d" add -A && git -C "$d" -c user.name=t -c user.email=t@t commit -qm t \
      || { echo "FAIL cannot create the disposable Git repository"; exit 1; }
    [ "$(git -C "$d" branch --show-current)" = "$branch" ] || { echo "FAIL disposable repo not on $branch"; exit 1; }
  fi
  # Only path packages depend on workspace Git metadata. Keep third-party releases pinned: a new upstream
  # release must not turn this branch-independence probe into an unrelated dependency upgrade.
  if COMPOSER_MIRROR_PATH_REPOS=1 ${COMPOSER_CMD:-composer} -d "$d/apps/$SERVICE" update 'edufy/*' 'axiomasoft/*' 'axioma-studio/*' 'agentools/*' 'knowkit/*' --no-install --no-scripts --no-interaction --no-progress >"$ROOT/$REL/$mode.log" 2>&1 \
     && diff <(summary "apps/$SERVICE/composer.lock") <(summary "$d/apps/$SERVICE/composer.lock") >"$ROOT/$REL/$mode.diff"; then
    echo "PASS $SERVICE lock identical when re-resolved ($mode${branch:+ on $branch}): $(summary "$d/apps/$SERVICE/composer.lock" | wc -l) packages"
  else
    rc=1; echo "FAIL $SERVICE lock differs or resolve failed ($mode)"; tail -n 20 "$ROOT/$REL/$mode.log"; [ ! -f "$ROOT/$REL/$mode.diff" ] || tail -n 20 "$ROOT/$REL/$mode.diff"
  fi
  branch=""
done
exit $rc
