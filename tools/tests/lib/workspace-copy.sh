# Shared by tools/tests/workspace-negatives.sh and tools/tests/ci-negatives.sh: a disposable copy of the
# workspace metadata tools/bin/workspace check reads (never the repository itself). Needs ROOT and TMP.
# P13: W10 (new-service --check) compares the generated app files and compose.yaml profiles, so the copy carries
# every app file except vendor/node_modules and runtime storage (their .gitignore placeholders kept) plus
# compose.yaml. No git call: the negatives also run in the tools container.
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
    && cp -r --parents architecture/schemas "$d"/ \
    && cp -r --parents architecture/generated contracts "$d"/ \
    && find modules -path '*/vendor' -prune -o -type f \( -path 'modules/*/*/src/*' \
         -o -path 'modules/*/*/tests/*' -o -path 'modules/*/*/routes/*' -o -name CONTEXT.md \) -print0 \
      | xargs -0 -r cp --parents -t "$d"/ \
    && { [ -f architecture/manifests/version-exceptions.json ] && cp --parents architecture/manifests/version-exceptions.json "$d"/ || true; } \
    && find .private -path '*/packages/core/composer.json' -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && find apps -type f \( -name .gitignore -o \( -not -path '*/vendor/*' -not -path '*/node_modules/*' \
         -not -path '*/storage/*' -not -path '*/bootstrap/cache/*' \) \) -not -path '*/vendor/*' -print0 \
      | xargs -0 -r cp --parents -t "$d"/ \
    && cp compose.yaml "$d"/ \
    && cp -r --parents tools/bin "$d"/)
  echo "$d"
}
