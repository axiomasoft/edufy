<?php

declare(strict_types=1);

namespace Identity\Tests\Feature\Boundary;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalCall;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Identity\Domain\Models\ActorCredential;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Actual Identity HTTP cookie/session/exchange/validate under its runtime LOGIN; installed wire client only. */
final class PrincipalSessionHostTest extends ServiceTestCase
{
    use CommittedDatabase;

    private Process $server;

    private Client $browser;

    private CookieJar $cookies;

    private User $account;

    private string $password;

    private string $url;

    private string $secret;

    private string $csrf;

    private PrincipalClient $principals;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('identity_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->password = bin2hex(random_bytes(24));
        $this->account = User::factory()->create(['password' => Hash::make($this->password)]);
        $this->secret = bin2hex(random_bytes(24));
        $address = OwnerApplications::address();
        $this->url = 'http://'.$address;
        $credentials = [
            ['caller' => 'community', 'sha256' => hash('sha256', $this->secret), 'testing' => true,
                'operations' => ['identity.principals.exchange', 'identity.principals.validate']],
            ['caller' => 'community', 'sha256' => hash('sha256', $this->secret.'ungranted'), 'testing' => true,
                'operations' => ['identity.principals.exchange']],
        ];
        $env = array_replace(getenv(), ['EDUFY_TEST_PROVIDERS' => '', 'DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'),
            'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'DB_SCHEMA' => 'identity', 'PHP_CLI_SERVER_WORKERS' => false,
            'EDUFY_TEST_DB_OWNER' => config('database.connections.fixture_admin.username'),
            'EDUFY_TEST_WIRE_CREDENTIALS' => json_encode($credentials, JSON_THROW_ON_ERROR)]);
        $root = dirname(__DIR__, 6);
        $this->server = new Process([PHP_BINARY, '-S', $address, $root.'/modules/identity/Identity/tests/Fixtures/community-principal-router.php'], $root, $env);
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
        $this->cookies = new CookieJar;
        $this->browser = new Client(['base_uri' => $this->url, 'cookies' => $this->cookies, 'http_errors' => false, 'timeout' => 5]);
        $reply = $this->login($this->account->email, $this->password);
        self::assertSame(200, $reply->getStatusCode());
        self::assertSame($this->account->id, $this->decodeReply($reply)['account_id']);
        $this->principals = $this->client($this->secret);
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->server->stop(0);
            $path = dirname(__DIR__, 6).'/storage/hybrid/principal-session-http';
            is_dir($path) || mkdir($path, 0775, true);
            file_put_contents($path.'/'.getenv('TEST_RUN_ID').'-'.substr(hash('sha256', $this->nameWithDataSet()), 0, 12).'.log', $this->server->getErrorOutput());
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public static function reauthentication(): array
    {
        return ['another account' => [true], 'failed password' => [false]];
    }

    #[DataProvider('reauthentication')]
    public function test_rotating_the_browser_login_retires_the_previous_session_and_its_actor_credentials(bool $success): void
    {
        $old = $this->issue('community');
        $previous = $this->credential($old);
        self::assertTrue($this->validate($old)->allowed);
        $next = User::factory()->create(['password' => Hash::make($this->password)]);
        $response = $this->login($next->email, $success ? $this->password : 'incorrect-password');
        self::assertSame($success ? 200 : 401, $response->getStatusCode());
        self::assertTrue($this->validate($old)->denied(), 'The previous login credential survived browser session rotation.');
        $session = LoginSession::query()->findOrFail($previous->session_id);
        self::assertNotNull($session->revoked_at);
        self::assertSame($previous->session_revision + 1, $session->revision);
        if ($success) {
            $fresh = $this->issue('community');
            $current = $this->credential($fresh);
            self::assertNotSame($previous->session_id, $current->session_id);
            self::assertSame($next->id, $this->validate($fresh)->facts['account_id']);
            self::assertNull($current->authorization);
            self::assertNull($current->source_credential_id);
        } else {
            self::assertSame(403, $this->exchange(['audience' => 'community'])->getStatusCode());
        }
    }

    public function test_cookie_csrf_machine_grant_audience_and_scope_checks_preserve_unscoped_identity_proof(): void
    {
        $community = $this->issue('community');
        $ai = $this->issue('ai');
        $school = $this->issue('school');
        $row = $this->credential($community);
        self::assertNull($row->authorization);
        self::assertNull($row->getRawOriginal('authorization'));
        self::assertNull($row->source_credential_id);
        $facts = $this->validate($community)->facts;
        self::assertSame($this->account->id, $facts['account_id']);
        self::assertSame(['account_id', 'session_revision', 'principal_revision', 'expires_at'], array_keys($facts));
        self::assertTrue($this->validate($ai, 'ai')->allowed);
        self::assertTrue($this->validate($school, 'school')->allowed);
        foreach ([[$ai, 'community'], [$school, 'community'], [$community, 'ai'], ['forged-actor', 'community']] as [$credential, $audience]) {
            self::assertTrue($this->validate($credential, $audience)->denied());
        }
        self::assertTrue($this->validate($community, secret: $this->secret.'wrong')->denied());
        self::assertTrue($this->validate($community, secret: $this->secret.'ungranted')->denied());
        self::assertSame(419, $this->exchange(['audience' => 'community'], csrf: 'wrong-csrf')->getStatusCode());
        self::assertSame(403, $this->exchange(['audience' => 'community'], actor: $community)->getStatusCode());
        self::assertSame(422, $this->exchange(['audience' => 'community', 'actor_id' => CallContext::uuid()])->getStatusCode());
        self::assertSame(403, $this->exchange(['audience' => 'community', 'school_id' => CallContext::uuid(),
            'permissions' => ['app.school.students.view']])->getStatusCode());
        $anonymous = new Client(['base_uri' => $this->url, 'cookies' => new CookieJar, 'http_errors' => false]);
        $csrf = $this->decodeReply($anonymous->get('/identity/csrf'))['csrf_token'];
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.exchange']);
        self::assertSame(403, $anonymous->post('/internal/v1/principals/exchange', ['headers' => [
            'Authorization' => 'Bearer '.$this->secret, 'X-CSRF-TOKEN' => $csrf],
            'json' => $context->envelope(['audience' => 'community'], false)])->getStatusCode());
        self::assertSame(3, ActorCredential::query()->where('account_id', $this->account->id)->count());
        $calls = count(file(TestResourceGuard::storageRoot().'/community-principal-calls.jsonl'));
        self::assertTrue(DB::transaction(fn (): PrincipalCall => $this->validate($community))->unreachable);
        self::assertCount($calls, file(TestResourceGuard::storageRoot().'/community-principal-calls.jsonl'));
    }

    public static function currentChanges(): array
    {
        return [['credential expiry'], ['credential revoke'], ['session expiry'], ['session revision'], ['principal revision'], ['logout']];
    }

    #[DataProvider('currentChanges')]
    public function test_current_owner_changes_are_observed_by_the_same_wire_client(string $change): void
    {
        $credential = $this->issue('community');
        self::assertTrue($this->validate($credential)->allowed);
        $row = $this->credential($credential);
        match ($change) {
            'credential expiry' => $row->forceFill(['expires_at' => now()->subMinute()])->save(),
            'credential revoke' => $row->forceFill(['revoked_at' => now()])->save(),
            'session expiry' => LoginSession::query()->whereKey($row->session_id)->update(['expires_at' => now()->subMinute()]),
            'session revision' => LoginSession::query()->whereKey($row->session_id)->increment('revision'),
            'principal revision' => User::query()->whereKey($this->account->id)->increment('principal_revision'),
            'logout' => self::assertSame(200, $this->browser->post('/identity/logout', ['headers' => ['X-CSRF-TOKEN' => $this->csrf]])->getStatusCode()),
        };
        self::assertTrue($this->validate($credential)->denied());
        self::assertTrue($this->validate($credential)->denied());
    }

    public static function privateAuthReplies(): array
    {
        return [['csrf', 200], ['session', 200], ['login', 200], ['logout', 200], ['exchange', 200], ['validate', 200],
            ['csrf refusal', 419], ['login refusal', 401], ['exchange refusal', 403], ['validate refusal', 403],
            ['machine refusal', 401], ['grant refusal', 403]];
    }

    #[DataProvider('privateAuthReplies')]
    public function test_authentication_http_responses_never_permit_storage_including_denials(string $reply, int $status): void
    {
        $response = match ($reply) {
            'csrf' => $this->browser->get('/identity/csrf'),
            'session' => $this->browser->get('/identity/session'),
            'login' => $this->login($this->account->email, $this->password),
            'logout' => $this->browser->post('/identity/logout', ['headers' => ['X-CSRF-TOKEN' => $this->csrf]]),
            'exchange' => $this->exchange(['audience' => 'community']),
            'validate' => $this->principalReply($this->issue('community')),
            'csrf refusal' => $this->exchange(['audience' => 'community'], csrf: 'wrong-csrf'),
            'login refusal' => $this->login($this->account->email, 'wrong-password'),
            'exchange refusal' => $this->exchange(['audience' => 'community'], actor: $this->issue('community')),
            'validate refusal' => $this->principalReply('forged-actor'),
            'machine refusal' => $this->principalReply($this->issue('community'), $this->secret.'wrong'),
            'grant refusal' => $this->principalReply($this->issue('community'), $this->secret.'ungranted'),
        };
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('identity_runtime', $response->getHeaderLine('X-Fixture-Runtime'));
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $response->getHeaderLine('Pragma'));
    }

    private function principalReply(string $credential, ?string $secret = null): ResponseInterface
    {
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'], $credential);

        return $this->browser->post('/internal/v1/principals/validate', ['headers' => [
            'Authorization' => 'Bearer '.($secret ?? $this->secret)],
            'json' => $context->envelope(['audience' => 'community'], false)]);
    }

    private function login(string $email, string $password): ResponseInterface
    {
        $this->csrf = $this->decodeReply($this->browser->get('/identity/csrf'))['csrf_token'];
        $reply = $this->browser->post('/identity/login', ['headers' => ['X-CSRF-TOKEN' => $this->csrf],
            'json' => ['email' => $email, 'password' => $password, 'actor_id' => CallContext::uuid()]]);
        // Login rotates the framework CSRF token along with the cookie session.
        $this->csrf = $this->decodeReply($this->browser->get('/identity/csrf'))['csrf_token'];

        return $reply;
    }

    private function issue(string $audience): string
    {
        $response = $this->exchange(['audience' => $audience]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decodeReply($response)['data']['result']['actor_credential'];
    }

    private function exchange(array $payload, ?string $actor = null, ?string $csrf = null): ResponseInterface
    {
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.exchange'], $actor);

        return $this->browser->post('/internal/v1/principals/exchange', ['headers' => [
            'Authorization' => 'Bearer '.$this->secret, 'X-CSRF-TOKEN' => $csrf ?? $this->csrf],
            'json' => $context->envelope($payload, false)]);
    }

    private function validate(string $credential, string $audience = 'community', ?string $secret = null): PrincipalCall
    {
        return ($secret === null ? $this->principals : $this->client($secret))->validate($audience, new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'], $credential));
    }

    private function client(string $secret): PrincipalClient
    {
        return new PrincipalClient(new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('community', 'identity', $this->url, $secret, testing: true)));
    }

    private function credential(string $secret): ActorCredential
    {
        return ActorCredential::query()->where('credential_hash', hash('sha256', $secret))->sole();
    }

    private function decodeReply(ResponseInterface $response): array
    {
        self::assertSame('identity_runtime', $response->getHeaderLine('X-Fixture-Runtime'),
            'HTTP '.$response->getStatusCode().': '.substr($this->server->getErrorOutput(), -2000));

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
