<?php

declare(strict_types=1);

namespace Messenger\Tests\Feature\Boundary;

use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\Auth\PrincipalUser;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Messenger\Infrastructure\Chatom\HttpPrincipalDirectory;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Actual Community HTTP/request guard and installed Identity client; separate owning LOGINs on guarded PG. */
final class PrincipalDirectoryHostTest extends ServiceTestCase
{
    use CommittedDatabase;

    private OwnerApplications $owners;

    private Client $browser;

    private string $identity;

    private string $community;

    private string $secret;

    private string $csrf;

    private string $credential;

    private Process $server;

    private int $callOffset = 0;

    private array $account;

    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('community_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->owners = new OwnerApplications;
        $this->account = $this->owner('new');
        $this->secret = bin2hex(random_bytes(24));
        $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR);
        $this->identity = $this->owners->serve('identity', [
            ['caller' => 'community', 'sha256' => hash('sha256', $this->secret), 'testing' => true,
                'operations' => ['identity.principals.exchange', 'identity.principals.validate']],
            ['caller' => 'community', 'sha256' => hash('sha256', $this->secret.'ungranted'), 'testing' => true,
                'operations' => ['identity.principals.exchange']],
        ], ['EDUFY_TEST_OWNER_RUNTIME' => $runtime['identity']['username']], router: 'modules/identity/Identity/tests/Fixtures/community-principal-router.php');
        $this->callOffset = count($this->calls());
        $this->browser = new Client(['base_uri' => $this->identity, 'cookies' => new CookieJar, 'http_errors' => false, 'timeout' => 5]);
        $csrf = $this->decode($this->browser->get('/identity/csrf'))['csrf_token'];
        $login = $this->browser->post('/identity/login', ['headers' => ['X-CSRF-TOKEN' => $csrf],
            'json' => ['email' => $this->account['email'], 'password' => $this->account['password']]]);
        self::assertSame(200, $login->getStatusCode());
        $this->csrf = $this->decode($this->browser->get('/identity/csrf'))['csrf_token'];
        $this->credential = $this->issue('community');
        foreach (['COMMUNITY_IDENTITY_URL' => $this->identity, 'COMMUNITY_IDENTITY_CREDENTIAL' => $this->secret] as $key => $value) {
            $this->savedEnv[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        app()->register(MessengerChatomServiceProvider::class);
        self::assertInstanceOf(HttpPrincipalDirectory::class, app(PrincipalDirectory::class));
        self::assertFalse(config('chatom.route.enabled'));
        $address = OwnerApplications::address();
        $this->community = 'http://'.$address;
        $env = array_replace(getenv(), ['EDUFY_TEST_PROVIDERS' => '', 'DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'),
            'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'PHP_CLI_SERVER_WORKERS' => false,
            'EDUFY_TEST_DB_OWNER' => $runtime['identity']['database_owner']]);
        $root = dirname(__DIR__, 6);
        $this->server = new Process([PHP_BINARY, '-S', $address, $root.'/modules/community/Messenger/tests/Fixtures/principal-router.php'], $root, $env);
        $this->server->setTimeout(null);
        $this->server->start();
        $ready = false;
        for ($i = 0; $i < 100; $i++) {
            $socket = @stream_socket_client('tcp://'.$address, $errno, $error, 0.05);
            if ($socket !== false) {
                fclose($socket);
                $ready = true;
                break;
            }
            usleep(20_000);
        }
        self::assertTrue($ready, $this->server->getErrorOutput());
    }

    protected function tearDown(): void
    {
        $path = dirname(__DIR__, 6).'/storage/hybrid/principal-session-http';
        is_dir($path) || mkdir($path, 0775, true);
        file_put_contents($path.'/'.getenv('TEST_RUN_ID').'-'.substr(hash('sha256', $this->nameWithDataSet()), 0, 12).'-consumer-calls.json', json_encode($this->calls(), JSON_THROW_ON_ERROR));
        if (isset($this->server)) {
            $this->server->stop(0);
            file_put_contents($path.'/'.getenv('TEST_RUN_ID').'-'.substr(hash('sha256', $this->nameWithDataSet()), 0, 12).'-community.log', $this->server->getErrorOutput());
        }
        if (isset($this->owners)) {
            $this->owners->stop();
        }
        foreach ($this->savedEnv as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        Auth::forgetGuards();
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_actual_request_uses_the_identity_account_and_grants_no_school_scope(): void
    {
        $reply = (new Client(['http_errors' => false, 'timeout' => 5]))->get($this->community.'/__fixture/principal', [
            'headers' => ['Accept' => 'application/json', 'X-Actor-Credential' => $this->credential,
                'X-Actor-Id' => CallContext::uuid(), 'X-School-Id' => CallContext::uuid()],
        ]);
        self::assertSame(200, $reply->getStatusCode(), (string) $reply->getBody());
        self::assertSame(['account' => $this->account['account'], 'login' => 'community_runtime'], json_decode((string) $reply->getBody(), true));
        $guard = $this->requestGuard($this->credential);
        $principal = $guard->user();
        self::assertInstanceOf(PrincipalUser::class, $principal);
        self::assertSame($this->account['account'], $principal->getAuthIdentifier());
        self::assertSame('community', $principal->audience);
        self::assertSame(['type' => 'audience', 'owner' => 'community', 'id' => null, 'purpose' => 'principal'], $principal->scope);
        self::assertNull($this->owner('inspect')['credentials'][0]['authorization']);
        foreach ($this->calls() as $call) {
            self::assertSame('identity_runtime', $call['login']);
            self::assertSame(200, $call['status']);
        }
    }

    public function test_foreign_audience_and_missing_or_forged_credentials_never_create_a_request_actor(): void
    {
        foreach ([$this->issue('school'), null, str_repeat('x', 43)] as $credential) {
            $headers = ['Accept' => 'application/json', 'X-Actor-Id' => $this->account['account']];
            if ($credential !== null) {
                $headers['X-Actor-Credential'] = $credential;
            }
            $reply = (new Client(['http_errors' => false, 'timeout' => 5]))->get($this->community.'/__fixture/principal', ['headers' => $headers]);
            self::assertSame(401, $reply->getStatusCode(), (string) $reply->getBody());
        }
    }

    public static function revocations(): array
    {
        return array_map(static fn (string $change): array => [$change], ['revoke', 'session_revision', 'principal_revision', 'credential_expired', 'blocked']);
    }

    #[DataProvider('revocations')]
    public function test_a_warm_guard_and_next_http_request_recheck_current_owner_facts(string $change): void
    {
        $guard = $this->requestGuard($this->credential);
        self::assertInstanceOf(PrincipalUser::class, $guard->user());
        $before = count($this->calls());
        $this->owner($change);
        self::assertNull($guard->user());
        self::assertCount($before + 1, $this->calls());
        $reply = (new Client(['http_errors' => false, 'timeout' => 5]))->get($this->community.'/__fixture/principal', [
            'headers' => ['Accept' => 'application/json', 'X-Actor-Credential' => $this->credential],
        ]);
        self::assertSame(401, $reply->getStatusCode(), (string) $reply->getBody());
    }

    public static function rejectedCallers(): array
    {
        return ['wrong credential' => ['wrong'], 'missing validate grant' => ['ungranted']];
    }

    #[DataProvider('rejectedCallers')]
    public function test_current_machine_authentication_is_required_after_a_prior_success(string $suffix): void
    {
        $guard = $this->requestGuard($this->credential);
        self::assertInstanceOf(PrincipalUser::class, $guard->user());
        putenv('COMMUNITY_IDENTITY_CREDENTIAL='.$this->secret.$suffix);
        app()->forgetInstance(PrincipalDirectory::class);
        self::assertNull($guard->user());
        self::assertSame($suffix === 'wrong' ? 401 : 403, array_slice($this->calls(), -1)[0]['status']);
        putenv('COMMUNITY_IDENTITY_CREDENTIAL='.$this->secret);
        app()->forgetInstance(PrincipalDirectory::class);
        self::assertInstanceOf(PrincipalUser::class, $guard->user());
    }

    public function test_sql_transaction_refuses_validation_before_http_and_preserves_outside_resolution(): void
    {
        $guard = $this->requestGuard($this->credential);
        self::assertInstanceOf(PrincipalUser::class, $guard->user());
        $before = $this->calls();
        try {
            DB::transaction(fn () => $guard->user());
            self::fail('Actor validation crossed HTTP inside SQL.');
        } catch (CapabilityUnavailable) {
            self::assertSame($before, $this->calls());
        }
        self::assertInstanceOf(PrincipalUser::class, $guard->user());
    }

    public function test_owner_outage_never_reuses_a_previously_validated_principal(): void
    {
        $guard = $this->requestGuard($this->credential);
        self::assertInstanceOf(PrincipalUser::class, $guard->user());
        $this->owners->stop();
        $this->expectException(CapabilityUnavailable::class);
        $guard->user();
    }

    private function requestGuard(string $credential): Guard
    {
        app()->instance('request', Request::create('/__fixture/principal', server: ['HTTP_X_ACTOR_CREDENTIAL' => $credential]));
        Auth::forgetGuards();

        return Auth::guard('principal');
    }

    private function owner(string $action): array
    {
        $result = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/community-principal.php',
            ['action' => $action, 'account' => $this->account['account'] ?? null]);
        self::assertSame('identity_runtime', $result['login']);

        return $result;
    }

    private function issue(string $audience): string
    {
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.exchange']);
        $reply = $this->browser->post('/internal/v1/principals/exchange', [
            'headers' => ['Authorization' => 'Bearer '.$this->secret, 'X-CSRF-TOKEN' => $this->csrf],
            'json' => $context->envelope(['audience' => $audience], false),
        ]);
        self::assertSame(200, $reply->getStatusCode(), (string) $reply->getBody());

        return $this->decode($reply)['data']['result']['actor_credential'];
    }

    private function decode(ResponseInterface $reply): array
    {
        self::assertSame('identity_runtime', $reply->getHeaderLine('X-Fixture-Runtime'));

        return json_decode((string) $reply->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function calls(): array
    {
        $path = dirname(__DIR__, 6).'/apps/identity/storage/framework/testing/runs/'.getenv('TEST_RUN_ID').'/community-principal-calls.jsonl';

        return is_file($path) ? array_slice(array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)), $this->callOffset) : [];
    }
}
