<?php

declare(strict_types=1);

namespace Messenger\Tests\Feature\Boundary;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ArchiveChannel;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\UpdateChannel;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Messenger\Application\ChatTranscript\BindTranscript;
use Messenger\Application\Ports\Ai\TranscriptAuthority;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Chatom\ChatomMessengerDriver;
use Messenger\Infrastructure\Chatom\TranscriptChannelAccess;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Real native Community migrations/writers + separate Ai/Identity/School HTTP; no model/runtime journey claim. */
final class TranscriptAuthorityHostTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const STUDENT = '01920000-0000-7000-8000-0000000000b1';

    private const DISCLOSURE = 'ai.disclosure.assistant-label.v1';

    private const PURPOSES = ['bind', 'intake', 'delivery', 'display'];

    private OwnerApplications $owners;

    private Process $server;

    private string $school;

    private string $channel;

    private array $family;

    private WireClient $writer;

    private array $aiEnv;

    private string $aiSecret;

    private array $saved = [];

    private ?string $realBase = null;

    protected function setUp(): void
    {
        $this->saved['MESSENGER_CHATOM_ENABLED'] = getenv('MESSENGER_CHATOM_ENABLED');
        putenv('MESSENGER_CHATOM_ENABLED=true');
        parent::setUp(); // Normal native provider migrations run before switching to the owning runtime LOGIN.
        OwnerRuntimeFixture::connect();
        self::assertSame('community_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->owners = new OwnerApplications;
        $this->school = (string) Str::uuid7();
        $this->family = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/transcript-consent.php',
            ['action' => 'family', 'student' => self::STUDENT]);
        $identitySecret = bin2hex(random_bytes(24));
        $aiIdentitySecret = bin2hex(random_bytes(24));
        $schoolSecret = bin2hex(random_bytes(24));
        $aiSecret = bin2hex(random_bytes(24));
        $communitySecret = bin2hex(random_bytes(24));
        $identity = $this->owners->serve('identity', [
            $this->grant('community', $identitySecret, ['identity.principals.validate', 'identity.principal.resolve', 'identity.consent.grant', 'identity.consent.revoke']),
            $this->grant('ai', $aiIdentitySecret, ['identity.principals.validate', 'identity.principal.resolve', 'identity.consent.read']),
        ]);
        $this->writer = new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'), new OwnerEndpoint('community', 'identity', $identity, $identitySecret, testing: true));
        $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/material-passage.php',
            ['action' => 'seed', 'school' => $this->school, 'actor' => self::STUDENT]);
        $school = $this->owners->serve('school', [$this->grant('community', $schoolSecret, ['school.actor_context.resolve']),
            $this->grant('ai', $schoolSecret, ['school.actor_context.resolve'])]);
        foreach (['COMMUNITY_IDENTITY_URL' => $identity, 'COMMUNITY_IDENTITY_CREDENTIAL' => $identitySecret,
            'COMMUNITY_SCHOOL_URL' => $school, 'COMMUNITY_SCHOOL_CREDENTIAL' => $schoolSecret] as $name => $value) {
            $this->saved[$name] = getenv($name);
            putenv($name.'='.$value);
        }
        $address = OwnerApplications::address();
        $community = 'http://'.$address;
        $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR);
        $env = array_replace(getenv(), ['EDUFY_TEST_PROVIDERS' => '', 'DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'),
            'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'PHP_CLI_SERVER_WORKERS' => false,
            'EDUFY_TEST_DB_OWNER' => $runtime['identity']['database_owner'],
            'EDUFY_TEST_WIRE_CREDENTIALS' => json_encode([$this->grant('ai', $communitySecret, ['community.visibility.check'])], JSON_THROW_ON_ERROR)]);
        $this->server = new Process([PHP_BINARY, '-S', $address, dirname(__DIR__, 2).'/Fixtures/native-transcript-router.php'], dirname(__DIR__, 6), $env);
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
        $this->aiSecret = $aiSecret;
        $this->aiEnv = [
            'AI_CHATOM_TRANSCRIPT_ENABLED' => 'true', 'AI_CHATOM_ASSISTANT_REF' => 'assistant.synthetic',
            'AI_IDENTITY_URL' => $identity, 'AI_IDENTITY_CREDENTIAL' => $aiIdentitySecret,
            'AI_SCHOOL_URL' => $school, 'AI_SCHOOL_CREDENTIAL' => $schoolSecret,
            'AI_COMMUNITY_URL' => $community, 'AI_COMMUNITY_CREDENTIAL' => $communitySecret,
        ];
        $ai = $this->owners->serve('ai', [$this->grant('community', $aiSecret, ['ai.chat_transcript.authority'])], $this->aiEnv);
        config(['messenger.ai.url' => $ai, 'messenger.ai.credential' => $aiSecret]);
        app(EventRegistry::class);
        $catalog = ServiceCatalog::read('capabilities.json');
        $temporary = TestResourceGuard::storageRoot().'/native-composition-'.Str::uuid7();
        $base = $temporary.'/apps/community';
        mkdir($base.'/bootstrap/catalog', 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $name) {
            copy(ServiceCatalog::path($name), $base.'/bootstrap/catalog/'.$name);
        }
        foreach (['community.application.messengerevents.publish', 'community.infrastructure.persistence.channelmetastorerepository.create',
            'community.infrastructure.persistence.channelmetastorerepository.findByChatomRef'] as $id) {
            $catalog['capabilities'][$id]['available'] = true;
            $catalog['capabilities'][$id]['reason'] = 'Named native transcript component fixture only; production admission remains disabled.';
        }
        file_put_contents($base.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        symlink(dirname(__DIR__, 6).'/contracts', $temporary.'/contracts');
        $this->realBase = $this->app->basePath();
        $this->app->setBasePath($base);
        $request = Request::create('/__fixture/native-transcript', 'POST', server: ['HTTP_X_ACTOR_CREDENTIAL' => $this->family['student']['credential']]);
        $this->app->instance('request', $request);
        Auth::forgetGuards();
        self::assertFalse(config('chatom.route.enabled'));
    }

    protected function tearDown(): void
    {
        if ($this->realBase !== null) {
            $this->app->setBasePath($this->realBase);
        }
        if (isset($this->server)) {
            $this->server->stop();
        }
        if (isset($this->owners)) {
            $this->owners->stop();
        }
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        Auth::forgetGuards();
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_native_private_channel_authority_returns_exact_refs_and_rechecks_revoke_and_archive(): void
    {
        $this->scope(function (): void {
            $this->channel = app(ChatomMessengerDriver::class)->createChannel(ChannelKind::Group, $this->school, [self::STUDENT])->ref;
            $grant = $this->write('grant');
            self::assertGreaterThan(0, app(TranscriptChannelAccess::class)->current(
                $this->channel, self::STUDENT, 'assistant.synthetic', 'bind'));
            $authority = app(TranscriptAuthority::class);
            $facts = $this->facts($authority, 'bind');
            self::assertSame('school:'.$this->school, $facts['tenant']);
            self::assertSame(self::STUDENT, $facts['subject_ref']);
            self::assertSame($this->channel, $facts['channel_ref']);
            self::assertSame('assistant.synthetic', $facts['assistant_ref']);
            self::assertSame('edufy:chatom:channel:'.$this->channel, $facts['session_ref']);
            self::assertSame('identity:consent:'.$grant['id'], $facts['consent_ref']);
            self::assertTrue($facts['disclosure_required']);
            self::assertSame(self::DISCLOSURE, $facts['disclosure_policy_ref']);
            $this->write('revoke');
            $this->denied(fn () => $this->facts($authority, 'bind'));
            $regrant = $this->write('grant');
            $after = $this->facts($authority, 'bind');
            self::assertSame('identity:consent:'.$regrant['id'], $after['consent_ref']);
            self::assertNotSame($facts['authorization_ref'], $after['authorization_ref']);
            $this->denied(fn () => $authority->current($this->channel, $this->family['parent']['id'], 'bind', $this->family['student']['credential']));
            $this->denied(fn () => $authority->current((string) Str::uuid7(), self::STUDENT, 'bind', $this->family['student']['credential']));
            app(TenantContext::class)->runFor(new TenantKey('school', (string) Str::uuid7()),
                fn () => $this->denied(fn () => $this->facts($authority, 'bind')));
            $id = ChannelId::from($this->channel);
            $channels = app(Channels::class);
            $snapshot = $channels->find(new FindChannel($id));
            $channels->archive(new ArchiveChannel($id, ActorRef::of('account', self::STUDENT), $snapshot->revision));
            $this->denied(fn () => $this->facts($authority, 'bind'));
        });
    }

    public function test_native_binding_writer_persists_exact_facts_and_binds_each_checked_purpose(): void
    {
        $this->scope(function (): void {
            $this->channel = app(ChatomMessengerDriver::class)->createChannel(ChannelKind::Group, $this->school, [self::STUDENT])->ref;
            $grant = $this->write('grant');
            $binding = app(BindTranscript::class)->execute(new MessengerChannelRef($this->channel));
            self::assertSame('identity:consent:'.$grant['id'], $binding['consent_ref']);
            self::assertEquals($binding, ChannelMeta::query()->where('chatom_channel_ref', $this->channel)->sole()->agentools_binding);
            self::assertEquals($binding, app(BindTranscript::class)->execute(new MessengerChannelRef($this->channel)));
            $originalUrl = config('messenger.ai.url');
            $otherAssistant = $this->owners->serve('ai', [$this->grant('community', $this->aiSecret, ['ai.chat_transcript.authority'])],
                array_replace($this->aiEnv, ['AI_CHATOM_ASSISTANT_REF' => 'assistant.other']));
            config(['messenger.ai.url' => $otherAssistant]);
            try {
                app(BindTranscript::class)->execute(new MessengerChannelRef($this->channel));
                self::fail('A different real assistant authority cannot replace an existing binding.');
            } catch (AuthorizationException $error) {
                self::assertSame('MESSENGER_TRANSCRIPT_BINDING_CONFLICT', $error->getMessage());
            } finally {
                config(['messenger.ai.url' => $originalUrl]);
            }
            self::assertEquals($binding, ChannelMeta::query()->where('chatom_channel_ref', $this->channel)->sole()->agentools_binding);
            $authority = app(TranscriptAuthority::class);
            $refs = [];
            foreach (self::PURPOSES as $purpose) {
                $facts = $this->facts($authority, $purpose);
                self::assertSame($binding['subject_ref'], $facts['subject_ref']);
                self::assertSame($binding['channel_ref'], $facts['channel_ref']);
                self::assertSame($binding['consent_ref'], $facts['consent_ref']);
                self::assertSame(self::DISCLOSURE, $facts['disclosure_policy_ref']);
                $refs[] = $facts['authorization_ref'];
            }
            self::assertCount(4, array_unique($refs), 'Authority references must bind the checked purpose.');
            $id = ChannelId::from($this->channel);
            $channels = app(Channels::class);
            $snapshot = $channels->find(new FindChannel($id));
            $beforeUpdate = $this->facts($authority, 'display');
            $channels->update(new UpdateChannel($id, ActorRef::of('account', self::STUDENT), $snapshot->revision, title: 'Updated native channel'));
            $afterUpdate = $this->facts($authority, 'display');
            self::assertNotSame($beforeUpdate['authorization_ref'], $afterUpdate['authorization_ref']);
            self::assertSame($beforeUpdate['policy_revision'], $afterUpdate['policy_revision']);
            $this->write('revoke');
            $this->denied(fn () => app(BindTranscript::class)->execute(new MessengerChannelRef($this->channel)));
            self::assertEquals($binding, ChannelMeta::query()->where('chatom_channel_ref', $this->channel)->sole()->agentools_binding);
            foreach (self::PURPOSES as $purpose) {
                $this->denied(fn () => $this->facts($authority, $purpose));
            }
            $regrant = $this->write('grant');
            $rebound = app(BindTranscript::class)->execute(new MessengerChannelRef($this->channel));
            self::assertSame('identity:consent:'.$regrant['id'], $rebound['consent_ref']);
            self::assertSame($binding['session_ref'], $rebound['session_ref']);
            self::assertNotSame($binding['authorization_ref'], $rebound['authorization_ref']);
            self::assertEquals($rebound, ChannelMeta::query()->where('chatom_channel_ref', $this->channel)->sole()->agentools_binding);
        });
    }

    private function facts(TranscriptAuthority $authority, string $purpose): array
    {
        return $authority->current($this->channel, self::STUDENT, $purpose, $this->family['student']['credential']);
    }

    private function write(string $action): array
    {
        $reply = $this->writer->call('identity.consent.'.$action, ['request' => ['actor_id' => $this->family['parent']['id'],
            'student_id' => self::STUDENT, 'type' => 'personal_data', 'scope' => 'school', 'school_id' => $this->school, 'policy_version' => 'native-transcript.v1']],
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'identity', 'id' => $this->school, 'purpose' => 'consent.'.$action],
                actorCredential: $this->family['parent']['credential']));
        self::assertTrue($reply->ok(), json_encode($reply, JSON_THROW_ON_ERROR));

        return $reply->data['result'];
    }

    private function grant(string $caller, string $secret, array $operations): array
    {
        return ['caller' => $caller, 'sha256' => hash('sha256', $secret), 'testing' => true, 'operations' => $operations];
    }

    private function scope(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function denied(callable $operation): void
    {
        try {
            $operation();
            self::fail('Current transcript authority must deny.');
        } catch (AuthorizationException) {
            self::assertTrue(true);
        }
    }
}
