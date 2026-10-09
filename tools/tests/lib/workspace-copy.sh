# Shared by tools/tests/workspace-negatives.sh and tools/tests/ci-negatives.sh (A5.2): a disposable copy of the
# workspace metadata tools/bin/workspace check reads (never the repository itself). Needs ROOT and TMP.
workspace_copy() {
  local d="$TMP/ws"; rm -rf "$d"; mkdir -p "$d"
  (cd "$ROOT" && find apps -maxdepth 2 \( -name composer.json -o -name composer.lock -o -name service.json \) -print0 \
      | xargs -0 -I{} cp --parents {} "$d"/ \
    && find apps -path 'apps/*/bootstrap/catalog/*.json' -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && find modules -mindepth 3 -maxdepth 3 -name composer.json -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && find packages -mindepth 2 -maxdepth 2 -name composer.json -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && find modules -path 'modules/*/*/database/migrations/*.php' -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && cp -r --parents packages/kernel/src packages/runtime/src packages/testing/src "$d"/ \
    && cp --parents architecture/manifests/private-packages.json architecture/manifests/profiles.json architecture/manifests/modules.json architecture/manifests/capabilities.json architecture/manifests/data-ownership.json "$d"/ \
    && { [ -f architecture/manifests/version-exceptions.json ] && cp --parents architecture/manifests/version-exceptions.json "$d"/ || true; } \
    && find .private -path '*/packages/core/composer.json' -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && cp -r --parents tools/bin "$d"/)
  echo "$d"
}

