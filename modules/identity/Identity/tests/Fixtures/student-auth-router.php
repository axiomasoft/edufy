<?php

declare(strict_types=1);

use Edufy\Testing\ServiceWorker;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/apps/identity/vendor/autoload.php';

/** Persist the real cookie flow only in guarded run storage, after the normal boot/DB guards. */
final class CommunityPrincipalFileSession
{
    public function handle(Request $request, Closure $next): mixed
    {
        $root = TestResourceGuard::storageRoot();
        if (! app()->environment('testing') || storage_path() !== $root) {
            throw new RuntimeException('Principal HTTP fixture requires guarded run storage.');
        }
        $path = $root.'/framework/community-principal-sessions';
        is_dir($path) || mkdir($path, 0700, true);
        config()->set(['session.driver' => 'file', 'session.files' => $path]);

        return $next($request);
    }
}

try {
    ServiceWorker::boot();
} catch (Throwable $error) {
    error_log('Identity HTTP fixture boot: '.$error->getMessage());
    throw $error;
}
$login = DB::selectOne('SELECT session_user AS login')->login;
if (! app()->environment('testing') || $login !== (json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR)['identity']['username'] ?? null) || $login !== 'identity_runtime') {
    throw new RuntimeException('Principal HTTP fixture requires the canonical Identity runtime LOGIN.');
}
config()->set('identity.wire.credentials', json_decode(getenv('EDUFY_TEST_WIRE_CREDENTIALS'), true, flags: JSON_THROW_ON_ERROR));
$kernel = app(Kernel::class);
$kernel->prependMiddlewareToGroup('web', CommunityPrincipalFileSession::class);
if (is_file(getenv('EDUFY_STUDENT_CLOCK_FILE') ?: '/nonexistent')) {
    Carbon::setTestNow(trim(file_get_contents(getenv('EDUFY_STUDENT_CLOCK_FILE'))));
}
$request = Request::capture();
$response = $kernel->handle($request);
$login = DB::selectOne('SELECT session_user AS login')->login;
// Raw bodies, cookie values and bearer/actor secrets are never recorded.
file_put_contents(getenv('EDUFY_STUDENT_TRACE_FILE'), json_encode([
    'path' => $request->getPathInfo(), 'method' => $request->method(), 'status' => $response->getStatusCode(),
    'login' => $login, 'cookies' => array_keys($request->cookies->all()),
    'authorization' => $request->hasHeader('Authorization'), 'csrf' => $request->hasHeader('X-CSRF-TOKEN'),
    'custom_header' => $request->hasHeader('X-Do-Not-Forward'),
    'payload_keys' => array_keys((array) $request->input('payload', [])),
    'audience' => $request->input('payload.audience'),
    'actor_credential_present' => $request->input('actor_credential') !== null,
], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
$response->headers->set('X-Fixture-Runtime', $login);
$response->send();
$kernel->terminate($request, $response);
