<?php

declare(strict_types=1);

namespace Tests\Component;

use Edufy\Runtime\ServiceIdentity;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\OwnerApplications;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 4).'/tools/testing/OwnerApplications.php';

/** Real student HTTP -> real Identity HTTP/PG16. HTTPS cookie policy over explicit loopback-only fixture transport. */
final class StudentAuthHostTest extends ServiceTestCase
{
    private OwnerApplications $owners;

    private Process $server;

    private Client $browser;

    private CookieJar $cookies;

    private string $identityUrl;

    private string $address;

    private string $secret;

    private string $key;

    private string $trace;

    private string $clock;

    private array $account;

    private string $csrf;

    private array $serverLogs = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('student', app(ServiceIdentity::class)->id);
        self::assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        self::assertSame('1', (string) config('database.connections.pgsql.port'));
        self::assertFalse(class_exists('Identity\\Domain\\Models\\User'));
        $this->owners = new OwnerApplications;
        $this->account = $this->fixture(['action' => 'new']);
        $this->secret = bin2hex(random_bytes(24));
        $this->key = 'base64:'.base64_encode(random_bytes(32));
        self::assertNotSame(config('app.key'), $this->key);
        $suffix = substr(hash('sha256', $this->nameWithDataSet()), 0, 12);
        $this->trace = TestResourceGuard::storageRoot().'/auth-trace-'.$suffix.'.jsonl';
        $this->clock = TestResourceGuard::storageRoot().'/auth-clock-'.$suffix;
        $this->identityUrl = $this->owners->serve('identity', [
            ['caller' => 'student', 'sha256' => hash('sha256', $this->secret), 'testing' => true,
                'operations' => ['identity.principals.exchange', 'identity.principals.validate']],
            ['caller' => 'student', 'sha256' => hash('sha256', $this->secret.'exchange-only'), 'testing' => true,
                'operations' => ['identity.principals.exchange']],
            ['caller' => 'student', 'sha256' => hash('sha256', $this->secret.'no-grants'), 'testing' => true,
                'operations' => []],
        ], ['DB_HOST' => 'pgsql', 'DB_PORT' => '5432', 'SESSION_SECURE_COOKIE' => 'true',
            'SESSION_HTTP_ONLY' => 'true', 'SESSION_SAME_SITE' => 'lax', 'SESSION_DOMAIN' => '',
            'PHP_CLI_SERVER_WORKERS' => false, 'EDUFY_STUDENT_TRACE_FILE' => $this->trace,
            'EDUFY_STUDENT_CLOCK_FILE' => $this->clock], router: 'modules/identity/Identity/tests/Fixtures/student-auth-router.php');
        // The socket opens before the first Laravel boot. Verify the actual HTTP owner before starting the BFF.
        $ready = (new Client(['timeout' => 10, 'allow_redirects' => false]))->get($this->identityUrl.'/up');
        self::assertSame(200, $ready->getStatusCode());
        self::assertSame('identity_runtime', $ready->getHeaderLine('X-Fixture-Runtime'));
        $this->address = OwnerApplications::address();
        $this->startServer($this->secret);
        $this->cookies = new CookieJar;
        // Browser sends Secure cookies to the logical HTTPS origin. Only the terminal fixture transport uses HTTP loopback.
        $stack = HandlerStack::create();
        $port = (int) substr(strrchr($this->address, ':'), 1);
        $stack->push(Middleware::mapRequest(static fn (RequestInterface $r) => $r->withUri(
            $r->getUri()->withScheme('http')->withHost('127.0.0.1')->withPort($port))));
        $this->browser = new Client(['base_uri' => 'https://student.test', 'handler' => $stack,
            'cookies' => $this->cookies, 'http_errors' => false, 'allow_redirects' => false, 'timeout' => 8]);
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->stopServer();
        }
        if (isset($this->owners)) {
            $this->owners->stop();
        }
        if (isset($this->secret)) {
            foreach ($this->serverLogs as $log) {
                self::assertStringNotContainsString($this->secret, $log);
                self::assertStringNotContainsString($this->account['password'], $log);
                self::assertStringNotContainsString('actor_credential', $log);
            }
        }
        $evidence = dirname(__DIR__, 4).'/storage/hybrid/student-auth-host/'.getenv('TEST_RUN_ID');
        is_dir($evidence) || mkdir($evidence, 0775, true);
        $suffix = substr(hash('sha256', $this->nameWithDataSet()), 0, 12);
        if (isset($this->trace) && is_file($this->trace)) {
            copy($this->trace, $evidence.'/'.$suffix.'-calls.jsonl');
        }
        file_put_contents($evidence.'/'.$suffix.'-student.log', implode("\n", $this->serverLogs));
        $ownerLog = TestResourceGuard::storageRoot().'/owner-identity.log';
        if (is_file($ownerLog)) {
            copy($ownerLog, $evidence.'/identity.log');
        }
        parent::tearDown();
    }

    public function test_cookie_csrf_rotation_separate_exchange_and_online_validate_have_the_exact_call_graph(): void
    {
        $anonymous = $this->browser->get('/identity/session');
        self::assertSame('expired', $this->decodeReply($anonymous)['state']);
        $this->token();
        $before = $this->cookieValue('identity_session');
        $response = $this->login();
        self::assertSame('authenticated', $this->decodeReply($response)['state']);
        self::assertNotSame($before, $this->cookieValue('identity_session'));
        foreach ($response->getHeader('Set-Cookie') as $cookie) {
            self::assertStringContainsString('secure', strtolower($cookie));
            self::assertStringContainsString('httponly', strtolower($cookie));
            self::assertStringContainsString('samesite=lax', strtolower($cookie));
        }
        $this->token();
        $start = count($this->calls());
        $issued = $this->exchange();
        self::assertSame('authenticated', $this->decodeReply($issued)['state']);
        self::assertSame(['state', 'audience', 'expires_at'], array_keys($this->decodeReply($issued)));
        $current = $this->browser->get('/student-api/v1/auth/community');
        self::assertSame($this->account['account'], $this->decodeReply($current)['account_id']);
        $calls = array_slice($this->calls(), $start);
        self::assertSame(['/internal/v1/principals/exchange', '/internal/v1/principals/validate'], array_column($calls, 'path'));
        self::assertSame(['identity_session'], $calls[0]['cookies']);
        self::assertSame([], $calls[1]['cookies']);
        self::assertTrue($calls[0]['authorization']);
        self::assertTrue($calls[0]['csrf']);
        self::assertFalse($calls[0]['actor_credential_present']);
        self::assertTrue($calls[1]['actor_credential_present']);
        self::assertSame(['audience'], $calls[0]['payload_keys']);
        self::assertSame(['identity_runtime'], array_values(array_unique(array_column($calls, 'login'))));
        $proofs = $this->fixture(['action' => 'proofs', 'account' => $this->account['account']]);
        self::assertCount(1, $proofs['credentials']);
        self::assertNull($proofs['credentials'][0]['authorization']);
        self::assertSame('community', $proofs['credentials'][0]['audience']);
    }

    public static function reauthentications(): array
    {
        return ['successful' => [true], 'failed' => [false]];
    }

    #[DataProvider('reauthentications')]
    public function test_successful_and_failed_reauthentication_revoke_old_authority(bool $success): void
    {
        $this->loginAndExchange();
        $next = $this->fixture(['action' => 'new']);
        $reply = $this->login($next, $success ? $next['password'] : 'incorrect-password');
        self::assertSame($success ? 'authenticated' : 'denied', $this->decodeReply($reply)['state']);
        self::assertSame(401, $this->browser->get('/student-api/v1/auth/community')->getStatusCode());
        $old = $this->fixture(['action' => 'proofs', 'account' => $this->account['account']]);
        self::assertNotNull($old['sessions'][0]['revoked_at']);
        self::assertGreaterThan(1, $old['sessions'][0]['revision']);
        $this->token();
        self::assertSame($success ? 200 : 403, $this->exchange()->getStatusCode());
        if ($success) {
            self::assertSame($next['account'], $this->decodeReply($this->browser->get('/student-api/v1/auth/community'))['account_id']);
        }
    }

    public function test_logout_revokes_owner_session_and_cannot_be_replaced_by_machine_bearer(): void
    {
        $this->loginAndExchange();
        $reply = $this->browser->post('/identity/logout', ['headers' => ['X-CSRF-TOKEN' => $this->csrf]]);
        self::assertSame('expired', $this->decodeReply($reply)['state']);
        self::assertSame(401, $this->browser->get('/student-api/v1/auth/community')->getStatusCode());
        $this->token();
        self::assertSame(403, $this->exchange()->getStatusCode());
        $old = $this->fixture(['action' => 'proofs', 'account' => $this->account['account']]);
        self::assertNotNull($old['sessions'][0]['revoked_at']);
    }

    public function test_csrf_body_and_route_allowlists_reject_forgery_without_forwarding_credentials_or_internal_routes(): void
    {
        $this->token();
        self::assertSame(419, $this->login(csrf: 'wrong')->getStatusCode());
        $this->login();
        $this->token();
        self::assertSame(419, $this->exchange(csrf: 'wrong')->getStatusCode());
        $count = count($this->calls());
        foreach (['/internal/v1/principals/exchange', '/identity/government/vetting/approve',
            '/identity/arbitrary', '/student-api/v1/auth/content/exchange'] as $path) {
            self::assertSame(404, $this->browser->post($path)->getStatusCode());
        }
        foreach ([['actor_id' => $this->account['account']], ['audience' => 'ai'], ['school_id' => 'foreign'],
            ['permissions' => ['all']], ['role' => 'student'], ['actor_credential' => 'forged']] as $body) {
            self::assertSame(422, $this->exchange(body: $body)->getStatusCode());
        }
        self::assertCount($count, $this->calls());
        $this->cookies->setCookie(new SetCookie(['Name' => 'foreign_owner', 'Value' => 'secret-cookie',
            'Domain' => 'student.test', 'Path' => '/', 'Secure' => true]));
        $reply = $this->exchange(headers: ['Authorization' => 'Bearer forged-machine', 'X-Do-Not-Forward' => 'private',
            'X-Actor-Id' => 'forged', 'X-Actor-Credential' => 'forged']);
        self::assertSame(200, $reply->getStatusCode());
        $calls = $this->calls();
        $call = $calls[array_key_last($calls)];
        self::assertSame(['identity_session'], $call['cookies']);
        self::assertFalse($call['custom_header']);
        self::assertFalse($call['actor_credential_present']);
        self::assertSame('community', $call['audience']);
    }

    public function test_missing_browser_cookie_and_wrong_audience_do_not_refresh_from_the_held_proof(): void
    {
        $this->loginAndExchange();
        $start = count($this->calls());
        self::assertSame(401, $this->browser->get('/student-api/v1/auth/ai')->getStatusCode());
        self::assertCount($start, $this->calls());
        $this->token();
        self::assertSame(200, $this->exchange(audience: 'ai')->getStatusCode());
        self::assertSame('ai', $this->decodeReply($this->browser->get('/student-api/v1/auth/ai'))['audience']);
        $this->cookies->clear('student.test', '/', 'identity_session');
        $start = count($this->calls());
        self::assertSame(401, $this->browser->get('/student-api/v1/auth/ai')->getStatusCode());
        self::assertSame(401, $this->exchange(audience: 'ai')->getStatusCode());
        self::assertCount($start, $this->calls());
    }

    public static function machineFailures(): array
    {
        return ['missing' => ['', 503], 'wrong' => ['wrong', 401], 'ungranted' => ['no-grants', 403],
            'validate ungranted' => ['exchange-only', 403]];
    }

    #[DataProvider('machineFailures')]
    public function test_real_identity_machine_credential_and_operation_grants_are_required(string $suffix, int $expected): void
    {
        $this->login();
        $this->token();
        $this->stopServer();
        $this->startServer($suffix === '' ? '' : ($suffix === 'wrong' ? 'wrong' : $this->secret.$suffix));
        $reply = $this->exchange();
        if ($suffix === 'exchange-only') {
            self::assertSame(200, $reply->getStatusCode());
            $reply = $this->browser->get('/student-api/v1/auth/community');
        }
        self::assertSame($expected, $reply->getStatusCode());
        self::assertContains($this->decodeReply($reply)['state'], ['denied', 'unavailable']);
    }

    public function test_owner_revoke_is_observed_without_positive_cache_and_outage_never_authenticates(): void
    {
        $this->loginAndExchange();
        self::assertSame(200, $this->browser->get('/student-api/v1/auth/community')->getStatusCode());
        $this->fixture(['action' => 'revoke', 'account' => $this->account['account']]);
        self::assertSame(403, $this->browser->get('/student-api/v1/auth/community')->getStatusCode());
        self::assertSame(401, $this->browser->get('/student-api/v1/auth/community')->getStatusCode());
        $this->loginAndExchange();
        $this->owners->stop();
        $reply = $this->browser->get('/student-api/v1/auth/community');
        self::assertSame('unavailable', $this->decodeReply($reply)['state']);
        self::assertSame(503, $reply->getStatusCode());
        $reply = $this->browser->get('/identity/session');
        self::assertSame('unavailable', $this->decodeReply($reply)['state']);
        $reply = $this->browser->post('/identity/logout', ['headers' => ['X-CSRF-TOKEN' => $this->csrf]]);
        self::assertSame('unavailable', $this->decodeReply($reply)['state']);
    }

    public function test_exact_held_credential_expiry_does_not_call_exchange_or_validate(): void
    {
        $issued = $this->loginAndExchange();
        $deadline = $this->decodeReply($issued)['expires_at'];
        file_put_contents($this->clock, Carbon::parse($deadline)->subMicrosecond()->format('Y-m-d\TH:i:s.u\Z'));
        self::assertSame(200, $this->browser->get('/student-api/v1/auth/community')->getStatusCode());
        file_put_contents($this->clock, $deadline);
        $count = count($this->calls());
        self::assertSame('expired', $this->decodeReply($this->browser->get('/student-api/v1/auth/community'))['state']);
        self::assertCount($count, $this->calls());
    }

    public function test_expired_owner_session_refuses_fresh_exchange_even_with_valid_machine_authority(): void
    {
        $this->loginAndExchange();
        $this->fixture(['action' => 'session_expired', 'account' => $this->account['account']]);
        self::assertSame(403, $this->browser->get('/student-api/v1/auth/community')->getStatusCode());
        $this->token();
        self::assertSame(403, $this->exchange()->getStatusCode());
        self::assertSame('expired', $this->decodeReply($this->browser->get('/identity/session'))['state']);
    }

    private function startServer(string $credential): void
    {
        $env = array_replace(getenv(), ['EDUFY_TEST_DATABASE' => 'none', 'EDUFY_TEST_PROVIDERS' => '',
            'APP_KEY' => $this->key, 'STUDENT_AUTH_ENABLED' => 'true', 'STUDENT_IDENTITY_URL' => $this->identityUrl,
            'STUDENT_IDENTITY_SERVICE_CREDENTIAL' => $credential, 'PHP_CLI_SERVER_WORKERS' => false,
            'EDUFY_STUDENT_CLOCK_FILE' => $this->clock]);
        $root = dirname(__DIR__, 4);
        $this->server = new Process([PHP_BINARY, '-S', $this->address, $root.'/apps/student/tests/Fixtures/router.php'], $root, $env);
        $this->server->setTimeout(null);
        $this->server->start();
        for ($i = 0; $i < 100; $i++) {
            $socket = @stream_socket_client('tcp://'.$this->address, $errno, $error, .05);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(20_000);
        }
        self::fail('Student HTTP did not start: '.$this->server->getErrorOutput());
    }

    private function stopServer(): void
    {
        $this->server->stop(0);
        $log = $this->server->getErrorOutput();
        $this->serverLogs[] = $log;
        file_put_contents(TestResourceGuard::storageRoot().'/student-http.log', $log, FILE_APPEND);
    }

    private function fixture(array $input): array
    {
        $result = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/community-principal.php', $input,
            ['DB_HOST' => 'pgsql', 'DB_PORT' => '5432']);
        self::assertSame('identity_runtime', $result['login']);

        return $result;
    }

    private function token(): void
    {
        $this->csrf = $this->decodeReply($this->browser->get('/identity/csrf'))['csrf_token'];
    }

    private function login(?array $account = null, ?string $password = null, ?string $csrf = null): ResponseInterface
    {
        $this->token();
        $account ??= $this->account;

        return $this->browser->post('/identity/login', ['headers' => ['X-CSRF-TOKEN' => $csrf ?? $this->csrf],
            'json' => ['email' => $account['email'], 'password' => $password ?? $account['password']]]);
    }

    private function loginAndExchange(): ResponseInterface
    {
        self::assertSame(200, $this->login()->getStatusCode());
        $this->token();
        $reply = $this->exchange();
        self::assertSame(200, $reply->getStatusCode(), (string) $reply->getBody());

        return $reply;
    }

    private function exchange(?string $csrf = null, ?array $body = null, array $headers = [], string $audience = 'community'): ResponseInterface
    {
        return $this->browser->post('/student-api/v1/auth/'.$audience.'/exchange', ['headers' => $headers + [
            'X-CSRF-TOKEN' => $csrf ?? $this->csrf], ...($body === null ? [] : ['json' => $body])]);
    }

    private function decodeReply(ResponseInterface $reply): array
    {
        self::assertStringContainsString('no-store', $reply->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('private', $reply->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $reply->getHeaderLine('Pragma'));
        $body = (string) $reply->getBody();
        self::assertStringNotContainsString($this->secret, $body);
        self::assertStringNotContainsString($this->account['password'], $body);
        self::assertStringNotContainsString('actor_credential', $body);

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    private function cookieValue(string $name): string
    {
        return $this->cookies->getCookieByName($name)?->getValue() ?? '';
    }

    private function calls(): array
    {
        return is_file($this->trace) ? array_map(static fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($this->trace, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
    }
}
