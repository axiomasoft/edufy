#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."

fail() {
    printf '%s\n' "$*" >&2
    exit 1
}

check_line() {
    rg -Fq -- "$2" "$1" || fail "Missing in $1: $2"
}

snippet=docker/nginx/documentation-internal.conf
for directive in \
    'location ^~ /_internal_docs/ {' \
    '    internal;' \
    'alias /var/www/html/var/private-documentation/site/;' \
    'add_header Cache-Control "private, no-store" always;' \
    'add_header X-Content-Type-Options "nosniff" always;' \
    'disable_symlinks on from=/var/www/html/var/private-documentation/site;'
do
    check_line "$snippet" "$directive"
done
check_line docs/.vitepress/config.mts "prefetchLinks: process.env.VITEPRESS_PRIVATE_DOCS !== '1'"

docker info >/dev/null
fixture=$(mktemp -d)
image="edufy-t43-documentation-smoke:$$"
container=
cleanup() {
    local status=$?
    if [[ -n "$container" ]]; then
        if (( status != 0 )); then
            docker logs "$container" >&2 || true
        fi
        docker rm -f "$container" >/dev/null || true
    fi
    docker image rm "$image" >/dev/null 2>&1 || true
    rm -rf "$fixture"
}
trap cleanup EXIT

stage="$fixture/identity-stage"
awk '/^FROM runtime AS identity-with-documentation$/ { found=1; next }
     /^FROM / && found { exit }
     found { print }' docker/app.Dockerfile > "$stage"
check_line "$stage" "COPY --chmod=644 $snippet "
check_line "$stage" 'nginx -t'
check_line "$stage" 'ENV IDENTITY_DOCS_X_ACCEL_REDIRECT=1'

base=$(awk '$1 == "FROM" && $3 == "AS" && $4 == "runtime" { print $2 }' docker/php/Dockerfile)
[[ "$base" =~ @sha256:[0-9a-f]{64}$ ]] || fail 'Expected a pinned runtime base in docker/php/Dockerfile'
mkdir -p "$fixture/docker/nginx" "$fixture/private-documentation/site/assets"
cp docker/nginx/default.conf "$snippet" "$fixture/docker/nginx/"
printf '%s\n' '<h1>Private documentation fixture</h1>' > "$fixture/private-documentation/site/index.html"
printf '%s\n' 'console.log("NGINX-only JS fixture");' > "$fixture/private-documentation/site/assets/app.js"
printf '%s\n' 'console.log("NGINX-only encoded JS fixture");' > "$fixture/private-documentation/site/assets/@search.js"
printf '%s\n' 'body { color: navy; }' > "$fixture/private-documentation/site/assets/app.css"
cat > "$fixture/index.php" <<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$files = [
    '/documentation/' => ['index.html', 'text/html; charset=utf-8'],
    '/documentation/assets/app.js' => ['assets/app.js', 'text/javascript; charset=utf-8'],
    '/documentation/assets/@search.js' => ['assets/%40search.js', 'text/javascript; charset=utf-8'],
    '/documentation/assets/app.css' => ['assets/app.css', 'text/css; charset=utf-8'],
];
header('Cache-Control: private, no-store');
if (! isset($files[$path])) {
    http_response_code(404);
    return;
}
if (($_SERVER['HTTP_X_TEST_ADMIN'] ?? '') !== '1') {
    header('Location: /documentation/login');
    return;
}
if (getenv('IDENTITY_DOCS_X_ACCEL_REDIRECT') !== '1') {
    http_response_code(500);
    return;
}
[$file, $type] = $files[$path];
header('Content-Type: '.$type);
if ($file === 'index.html') {
    header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'");
}
header('X-Accel-Redirect: /_internal_docs/'.$file);
header('X-Accel-Buffering: no');
PHP

# Build the production stage verbatim on the pinned web stack with fixture content.
{
    printf 'FROM %s AS runtime\n' "$base"
    cat <<'DOCKERFILE'
USER root
RUN install -d -m 755 /var/www/html/public
COPY --chmod=644 docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --chmod=644 index.php /var/www/html/public/index.php
USER www-data
RUN S6_INITIALIZED=true /etc/entrypoint.d/10-init-webserver-config.sh
FROM runtime AS identity-with-documentation
DOCKERFILE
    cat "$stage"
} > "$fixture/Dockerfile"
docker build --progress=plain --target identity-with-documentation --tag "$image" "$fixture"
container=$(docker run --detach --network none "$image")

url=http://127.0.0.1:8080
for (( attempt=0; attempt<30; attempt++ )); do
    if docker exec "$container" curl -fsS --max-time 1 "$url/documentation/" >/dev/null 2>&1; then
        break
    fi
    sleep 1
done

request() {
    local expected=$1 path=$2
    shift 2
    docker exec "$container" curl --silent --show-error --max-time 5 \
        --dump-header - --output /tmp/t43-response "$@" "$url$path" | tr -d '\r' > "$fixture/headers"
    cat "$fixture/headers"
    local status
    read -r _ status _ < "$fixture/headers"
    [[ "$status" == "$expected" ]] || fail "GET $path returned $status, expected $expected"
    if rg -qi '^X-Accel-Redirect:' "$fixture/headers"; then
        fail "GET $path exposed X-Accel-Redirect"
    fi
}

check_private_cache() {
    rg -qi '^Cache-Control: *private, no-store$' "$fixture/headers" || fail "Missing private, no-store"
    if rg -qi '^(Cache-Control:.*(public|immutable)|Expires:)' "$fixture/headers"; then
        fail "Unexpected cache headers"
    fi
}

request 404 /_internal_docs/index.html -H 'X-Test-Admin: 1'
request 404 /_internal_docs/assets/app.js -H 'X-Test-Admin: 1'
request 302 /documentation/assets/app.js
check_line "$fixture/headers" 'Location: /documentation/login'
check_private_cache
docker cp "$container:/tmp/t43-response" "$fixture/body"
[[ ! -s "$fixture/body" ]] || fail 'Guest response contains a body'

check_asset() {
    local path=$1 file=$2 mime=$3
    request 200 "$path" -H 'X-Test-Admin: 1'
    check_private_cache
    check_line "$fixture/headers" "Content-Type: $mime"
    check_line "$fixture/headers" 'X-Content-Type-Options: nosniff'
    check_line "$fixture/headers" 'Cross-Origin-Resource-Policy: same-origin'
    check_line "$fixture/headers" 'Referrer-Policy: no-referrer'
    docker cp "$container:/tmp/t43-response" "$fixture/body"
    cmp "$fixture/body" "$fixture/private-documentation/site/$file"
    printf 'GET %s returned exact fixture bytes\n' "$path"
}

check_asset /documentation/assets/app.js assets/app.js 'text/javascript; charset=utf-8'
check_asset /documentation/assets/@search.js assets/@search.js 'text/javascript; charset=utf-8'
check_asset /documentation/assets/app.css assets/app.css 'text/css; charset=utf-8'
check_asset /documentation/ index.html 'text/html; charset=utf-8'
check_line "$fixture/headers" "Content-Security-Policy: default-src 'self'; frame-ancestors 'none'"
printf '%s\n' 'Private documentation live Nginx checks passed.'
