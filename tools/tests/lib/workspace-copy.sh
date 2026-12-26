# shellcheck shell=bash
# Shared disposable workspace metadata snapshot. Callers supply immutable ROOT and a per-script TMP.
# The seed lives only under that invocation's TMP; case files never share mutable inodes with it or ROOT.
workspace_snapshot() (
  set -o pipefail
  local d="$1"
  cd "$ROOT" \
    && find apps -maxdepth 2 \( -name composer.json -o -name composer.lock -o -name service.json \) -print0 \
      | xargs -0 -r cp --parents -t "$d"/ \
    && find apps -path 'apps/*/bootstrap/catalog/*.json' -print0 | xargs -0 -r cp --parents -t "$d"/ \
    && find modules -mindepth 3 -maxdepth 3 -name composer.json -print0 | xargs -0 -r cp --parents -t "$d"/ \
    && find packages -mindepth 2 -maxdepth 2 -name composer.json -print0 | xargs -0 -r cp --parents -t "$d"/ \
    && find modules -path 'modules/*/*/database/migrations/*.php' -print0 | xargs -0 -r cp --parents -t "$d"/ \
    && cp -r --parents packages/kernel/src packages/runtime/src packages/testing/src "$d"/ \
    && cp --parents architecture/manifests/private-packages.json architecture/manifests/profiles.json architecture/manifests/modules.json architecture/manifests/capabilities.json architecture/manifests/data-ownership.json "$d"/ \
    && cp --parents architecture/manifests/unavailable-capabilities.json "$d"/ \
    && cp -r --parents architecture/schemas "$d"/ \
    && cp -r --parents architecture/generated contracts "$d"/ \
    && find modules -path '*/vendor' -prune -o -type f \( -path 'modules/*/*/src/*' \
         -o -path 'modules/*/*/tests/*' -o -path 'modules/*/*/routes/*' -o -name CONTEXT.md \) -print0 \
      | xargs -0 -r cp --parents -t "$d"/ \
    && cp --parents modules/platform/Platform/config/settings.php "$d"/ \
    && { if [ -f architecture/manifests/version-exceptions.json ]; then cp --parents architecture/manifests/version-exceptions.json "$d"/; fi; } \
    && find .private \( -path '*/packages/*/composer.json' -o -path '*/php/composer.json' -o -path '*/bridges/*/composer.json' -o -path '*/integrations/*/composer.json' \) -print0 | xargs -0 -r cp --parents -t "$d"/ \
    && find apps -type d -name vendor -prune -o -type f \( -name .gitignore -o \( -not -path '*/node_modules/*' \
         -not -path '*/storage/*' -not -path '*/bootstrap/cache/*' \) \) -print0 \
      | xargs -0 -r cp --parents -t "$d"/ \
    && cp compose.yaml "$d"/ \
    && cp -r --parents tools/bin "$d"/
)

workspace_copy() {
  local d="$TMP/ws" seed="$TMP/workspace-seed" pending rc
  rm -rf "$d" || return
  if [ ! -d "$seed" ]; then
    pending=$(mktemp -d "$TMP/.workspace-seed.XXXXXX") || return
    if workspace_snapshot "$pending" && mv "$pending" "$seed"; then
      :
    else
      rc=$?; rm -rf "$pending"; return "$rc"
    fi
  fi
  pending=$(mktemp -d "$TMP/.workspace-case.XXXXXX") || return
  if cp -a "$seed/." "$pending/" && mv "$pending" "$d"; then
    echo "$d"
  else
    rc=$?; rm -rf "$pending" "$d"; return "$rc"
  fi
}
