#!/usr/bin/env bash
# Check interpolation only: no service is built or started.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
php_bin="${EDUFY_PHP_BINARY:-php}"

unset COMPOSE_PROFILES
for manifest in apps/*/service.json; do
  id="${manifest#apps/}"
  id="${id%/service.json}"
  prefix="EDUFY_${id^^}"
  export "${prefix}_IMAGE=example.invalid/edufy/$id@sha256:$(printf '%064d' 1)" \
    "${prefix}_APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=" \
    "${prefix}_DB_PASSWORD=disposable-cookie-$id"
done
export DB_DATABASE='edufy_cookie_probe'
export DB_USERNAME='edufy_cookie_probe'
export DB_PASSWORD='disposable-cookie-probe-only'

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
compose_file=compose.prod.yaml
if [[ ${COMPOSE_PROD_TEST_RENDER:-0} == 1 ]]; then
  compose_file="$tmp/compose.prod.yaml"
  "$php_bin" tools/bin/compose-prod --render >"$compose_file"
fi
cat >"$tmp/check.php" <<'PHP'
<?php

declare(strict_types=1);

use App\StudentServiceProvider;
use Identity\Application\Sessions\IdentityAudience;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

$root = $argv[1];
$expected = $argv[2];
$config = json_decode(file_get_contents($argv[3]), true, flags: JSON_THROW_ON_ERROR);
require $root.'/tools/vendor/autoload.php';
require $root.'/apps/student/src/StudentServiceProvider.php';
require $root.'/modules/identity/Identity/src/Application/Sessions/IdentityAudience.php';
require $root.'/tools/bin/lib/workspace.php';
$roles = [];
foreach (EdufyTools\services() as $id => $manifest) {
    foreach (['http', 'worker', 'scheduler'] as $role) {
        if (isset($manifest['processes'][$role])) {
            $roles[] = $id.'-'.$role;
        }
    }
}
if (count($roles) !== 37 || array_diff(array_keys($config['services']), [...$roles, 'pgsql', 'redis']) !== []) {
    throw new RuntimeException('Unexpected default production role matrix.');
}
foreach ($roles as $role) {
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
$app = new Application($root.'/apps/student');
$app->detectEnvironment(static fn (): string => 'production');
$app->instance('config', new Repository(['session' => ['driver' => 'redis']]));
$app->instance('files', new Filesystem);
Facade::setFacadeApplication($app);
(new StudentServiceProvider($app))->boot();
if (config('session.secure') !== $secure || config('session.driver') !== 'redis') {
    throw new RuntimeException('Student provider diverged from Identity cookie policy or overrode the session driver.');
}
foreach (['http', 'https'] as $scheme) {
    $response = new Response;
    $response->headers->setCookie(new Cookie(IdentityAudience::COOKIE, 'cookie-probe', secure: $secure));
    $response->headers->setCookie(new Cookie(config('session.cookie'), 'cookie-probe', secure: config('session.secure')));
    $response->prepare(Request::create($scheme.'://localhost/identity/session'));
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->isSecure() !== ($parsed ?? ($scheme === 'https'))) {
            throw new RuntimeException('Session Secure cookie policy changed for '.$scheme);
        }
    }
}
PHP

for value in null true false; do
  if [ "$value" = null ]; then
    env -u SESSION_SECURE_COOKIE docker compose --env-file /dev/null -f "$compose_file" config --format json >"$tmp/config.json" 2>"$tmp/err"
  else
    SESSION_SECURE_COOKIE="$value" docker compose --env-file /dev/null -f "$compose_file" config --format json >"$tmp/config.json" 2>"$tmp/err"
  fi
  "$php_bin" "$tmp/check.php" "$ROOT" "$value" "$tmp/config.json"
done
echo 'compose-session-cookie: null/true/false passed for 37 Compose roles and Identity/Student cookies over HTTP/HTTPS'
