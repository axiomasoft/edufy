# Strict canonical vendor-sync protocol. Caller supplies its run-specific DC array.
sync_app() {
  local service=$1 rc=0 dump
  [[ "$service" =~ ^[a-z][a-z0-9_-]*$ ]] || return 1
  dump="$(printf '%q ' "${DC[@]}") run --rm --no-deps -T --entrypoint composer tools -d apps/$service dump-autoload -o -q"
  php tools/bin/lib/vendor-sync.php sync "$service" "$dump" || rc=$?
  case "$rc" in
    0) ;;
    2)
      rm -rf -- "apps/$service/vendor/edufy" "apps/$service/vendor/axiomasoft" || return 1
      "${DC[@]}" run --rm --no-deps -T --entrypoint composer tools -d "apps/$service" install --prefer-dist --no-interaction --no-progress || return 1
      php tools/bin/lib/vendor-sync.php mark "$service" || return 1
      # Composer path mirrors can retain different permission bits. Normalize
      # through the same canonical sync before the byte/attribute freshness check.
      rc=0
      php tools/bin/lib/vendor-sync.php sync "$service" "$dump" || rc=$?
      [ "$rc" = 0 ] || { echo "vendor-sync $service: post-install normalization failed (rc=$rc)" >&2; return 1; }
      ;;
    *) echo "vendor-sync $service: failed (rc=$rc)" >&2; return 1 ;;
  esac
  php tools/bin/lib/vendor-sync.php check "$service"
}
