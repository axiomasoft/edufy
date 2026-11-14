#!/usr/bin/env bash
# Check interpolation only: no service is built or started.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

export EDUFY_IMAGE='example.invalid/edufy:session-cookie-probe'
export APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
export DB_DATABASE='edufy_cookie_probe'
export DB_USERNAME='edufy_cookie_probe'
export DB_PASSWORD='disposable-cookie-probe-only'

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
cat >"$tmp/check.php" <<'PHP'
<?php

declare(strict_types=1);

use Identity\Application\Sessions\IdentityAudience;
use Illuminate\Support\Env;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

$root = $argv[1];
$expected = $argv[2];
$config = json_decode(file_get_contents($argv[3]), true, flags: JSON_THROW_ON_ERROR);
require $root.'/tools/vendor/autoload.php';
require $root.'/modules/identity/Identity/src/Application/Sessions/IdentityAudience.php';
foreach (['app', 'queue', 'scheduler'] as $role) {
    if (($config['services'][$role]['environment']['SESSION_SECURE_COOKIE'] ?? false) !== $expected) {
        throw new RuntimeException('Session Secure cookie override did not reach '.$role);
    }
}
// The framework env decoder interprets the Compose string, then Symfony applies
// Laravel's request-aware null policy when the HTTP response is prepared.
unset($_ENV['SESSION_SECURE_COOKIE'], $_SERVER['SESSION_SECURE_COOKIE']);
putenv('SESSION_SECURE_COOKIE='.$expected);
$secure = Env::get('SESSION_SECURE_COOKIE');
$parsed = match ($expected) {
    'true' => true,
    'false' => false,
    'null' => null,
};
if ($secure !== $parsed) {
    throw new RuntimeException('Session Secure cookie override was not decoded by Laravel.');
}
foreach (['http', 'https'] as $scheme) {
    $response = new Response;
    $response->headers->setCookie(new Cookie(IdentityAudience::COOKIE, 'cookie-probe', secure: $secure));
    $response->prepare(Request::create($scheme.'://localhost/identity/session'));
    $cookie = $response->headers->getCookies()[0];
    if ($cookie->isSecure() !== ($parsed ?? ($scheme === 'https'))) {
        throw new RuntimeException('Session Secure cookie policy changed for '.$scheme);
    }
}
PHP

for value in null true false; do
  if [ "$value" = null ]; then
    env -u SESSION_SECURE_COOKIE docker compose --env-file /dev/null -f compose.prod.yaml config --format json >"$tmp/config.json" 2>"$tmp/err"
  else
    SESSION_SECURE_COOKIE="$value" docker compose --env-file /dev/null -f compose.prod.yaml config --format json >"$tmp/config.json" 2>"$tmp/err"
  fi
  "${EDUFY_PHP_BINARY:-php}" "$tmp/check.php" "$ROOT" "$value" "$tmp/config.json"
done
echo 'compose-session-cookie: default auto-secure and explicit true/false passed for HTTP/HTTPS'
