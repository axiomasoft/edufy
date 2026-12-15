<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use AiCore\Application\ChatTranscript\TranscriptAuthority;
use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Infrastructure\Clients\Identity\HttpConsentService;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Actual AiCore consent binding → Identity HTTP/runtime LOGIN. Full native transcript remains unaccepted. */
final class TranscriptConsentHostTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const STUDENT = '01920000-0000-7000-8000-0000000000b1';

    private OwnerApplications $owners;

    private array $family;

    private string $school;

    private string $channel;

    private string $identityUrl;

    private string $secret;

    private WireClient $writer;

    private array $savedEnv = [];

    private array $communityEnv;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->owners = new OwnerApplications;
        $this->school = (string) Str::uuid7();
        $this->channel = (string) Str::uuid7();
        $this->family = $this->identity(['action' => 'family']);
        $this->secret = bin2hex(random_bytes(24));
        $writerSecret = bin2hex(random_bytes(24));
        $communitySecret = bin2hex(random_bytes(24));
        $this->identityUrl = $this->owners->serve('identity', [
            $this->grant('ai', $this->secret, ['identity.consent.read', 'identity.principal.resolve', 'identity.principals.validate']),
            $this->grant('ai', $this->secret.'ungranted', ['identity.principal.resolve']),
            $this->grant('community', $writerSecret, ['identity.consent.grant', 'identity.consent.revoke']),
            $this->grant('community', $communitySecret, ['identity.principal.resolve']),
        ], router: 'modules/identity/Identity/tests/Fixtures/transcript-consent-router.php');
        $this->writer = $this->wire($writerSecret, 'community');
        $schoolSecret = bin2hex(random_bytes(24));
        $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/material-passage.php',
            ['action' => 'seed', 'school' => $this->school, 'actor' => self::STUDENT]);
        $schoolUrl = $this->owners->serve('school', [$this->grant('ai', $schoolSecret, ['school.actor_context.resolve'])]);
        $this->communityEnv = ['MESSENGER_CHATOM_ENABLED' => 'true', 'COMMUNITY_IDENTITY_URL' => $this->identityUrl,
            'COMMUNITY_IDENTITY_CREDENTIAL' => $communitySecret];
        $communityUrl = $this->owners->serve('community', [$this->grant('ai', $communitySecret, ['community.visibility.check'])], $this->communityEnv);
        foreach (['AI_IDENTITY_URL' => $this->identityUrl, 'AI_IDENTITY_CREDENTIAL' => $this->secret,
            'AI_SCHOOL_URL' => $schoolUrl, 'AI_SCHOOL_CREDENTIAL' => $schoolSecret] as $key => $value) {
            $this->savedEnv[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        config(['aicore.chatom.enabled' => true, 'aicore.chatom.assistant_ref' => 'assistant.synthetic',
            'aicore.chatom.community_url' => $communityUrl, 'aicore.chatom.community_credential' => $communitySecret,
            'aicore.wire.credentials' => [$this->grant('community', $communitySecret, ['ai.chat_transcript.authority'])]]);
    }

    protected function tearDown(): void
    {
        if (isset($this->owners)) {
            $this->owners->stop();
        }
        foreach ($this->savedEnv as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        app(TenantContext::class)->clear();
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_live_consumer_observes_append_only_revoke_and_regrant_with_exact_owner_evidence(): void
    {
        $service = app(ConsentService::class);
        self::assertInstanceOf(HttpConsentService::class, $service);
        self::assertNull($this->current($service));
        $grant = $this->write('grant');
        $before = $this->identity(['action' => 'inspect']);
        $current = $this->current($service);
        self::assertTrue($current->granted);
        self::assertSame($grant['id'], $current->id);
        self::assertSame($this->family['parent']['id'], $current->actorId);
        self::assertSame(self::STUDENT, $current->studentId);
        self::assertSame($this->school, $current->schoolId);
        self::assertSame('personal_data', $current->type);
        self::assertSame('transcript-test.v1', $current->policyVersion);
        $revoked = $this->write('revoke');
        self::assertNotSame($grant['id'], $revoked['id']);
        $current = $this->current($service);
        self::assertFalse($current->granted);
        self::assertSame($revoked['id'], $current->id);
        self::assertFalse($service->isGranted(self::STUDENT, 'personal_data', $this->school));
        $after = $this->identity(['action' => 'inspect']);
        self::assertCount(2, $after['rows']);
        self::assertSame($before['rows'][0], $after['rows'][0], 'Revoke must preserve the original grant bytes.');
        $regrant = $this->write('grant');
        self::assertSame($regrant['id'], $this->current($service)->id);
        self::assertTrue($service->isGranted(self::STUDENT, 'personal_data', $this->school));
        self::assertCount(3, $this->identity(['action' => 'inspect'])['rows']);
        $read = array_values(array_filter($this->calls(), fn (array $call): bool => $call['path'] === '/internal/v1/consent/read'));
        self::assertNotEmpty($read);
        foreach ($read as $call) {
            self::assertSame('identity_runtime', $call['login']);
            self::assertSame(['type' => 'school', 'owner' => 'identity', 'id' => $this->school, 'purpose' => 'consent.read'], $call['scope']);
            self::assertSame(['student_id' => self::STUDENT, 'types' => ['personal_data'], 'school_id' => $this->school,
                'scope' => null, 'revocations_since' => null], $call['payload']);
        }
    }

    public function test_platform_foreign_school_other_type_and_object_scope_never_substitute_for_school_personal_data_consent(): void
    {
        $service = app(ConsentService::class);
        $this->write('grant', ['school_id' => null, 'scope' => 'platform']);
        $this->write('grant', ['school_id' => (string) Str::uuid7()]);
        $this->write('grant', ['type' => 'ai_parent_summary']);
        $this->write('grant', ['scope_type' => 'class', 'scope_id' => (string) Str::uuid7()]);
        self::assertNull($this->current($service));
        self::assertFalse($service->isGranted(self::STUDENT, 'personal_data', $this->school));
        $grant = $this->write('grant');
        self::assertSame($grant['id'], $this->current($service)->id);
        self::assertNull($service->current($this->family['parent']['id'], 'personal_data', ConsentScope::School, $this->school));
        self::assertNull($service->current(self::STUDENT, 'personal_data', ConsentScope::School, (string) Str::uuid7()));
    }

    public function test_actual_transcript_handler_requires_current_consent_for_every_purpose_and_never_fabricates_channel_authority(): void
    {
        $service = app(ConsentService::class);
        foreach (TranscriptAuthority::PURPOSES as $purpose) {
            $this->authorityDenied($purpose, 'ai.transcript.current_consent_required');
        }
        $this->write('grant');
        self::assertTrue($this->current($service)->granted);
        $native = $this->owners->run('community', 'modules/community/Messenger/tests/Fixtures/transcript-consent-channel.php',
            ['school' => $this->school, 'channel' => $this->channel, 'student' => self::STUDENT], $this->communityEnv);
        self::assertSame('community_runtime', $native['login']);
        self::assertSame('MESSENGER_TRANSCRIPT_CHANNEL_UNAVAILABLE', $native['denial']);
        self::assertFalse($native['member_access_bound']);
        // No native channel/member/runtime has been provisioned: current consent alone cannot produce disclosure refs.
        $this->authorityDenied('chatom.bind', 'ai.transcript.private_channel_required');
        $this->write('revoke');
        foreach (TranscriptAuthority::PURPOSES as $purpose) {
            $this->authorityDenied($purpose, 'ai.transcript.current_consent_required');
        }
    }

    public function test_current_consent_does_not_survive_missing_service_grant_wrong_credential_or_owner_outage(): void
    {
        $this->write('grant');
        $service = app(ConsentService::class);
        self::assertTrue($this->current($service)->granted);
        foreach ([$this->secret.'ungranted', str_repeat('wrong', 10)] as $secret) {
            putenv('AI_IDENTITY_CREDENTIAL='.$secret);
            $this->unavailable(fn () => $this->current(app(ConsentService::class)));
        }
        putenv('AI_IDENTITY_CREDENTIAL='.$this->secret);
        self::assertTrue($this->current($service)->granted);
        $this->owners->stop();
        $this->unavailable(fn () => $this->current($service));
    }

    public function test_sql_transaction_refuses_consent_and_transcript_reads_before_any_http_and_foreign_sql_is_denied(): void
    {
        $this->write('grant');
        $service = app(ConsentService::class);
        self::assertTrue($this->current($service)->granted);
        $before = count($this->calls());
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($service): void {
            DB::transaction(function () use ($service): void {
                $this->unavailable(fn () => $this->current($service));
                $this->unavailable(fn () => app(TranscriptAuthority::class)->current($this->channel, self::STUDENT, 'chatom.bind', $this->family['student']['credential']));
            });
        });
        self::assertSame($before, count($this->calls()));
        try {
            OwnerRuntimeFixture::foreignRead('identity.idt_consents');
            self::fail('AiCore must never read the Identity consent table.');
        } catch (QueryException $error) {
            self::assertSame('42501', $error->errorInfo[0]);
        }
    }

    private function authorityDenied(string $purpose, string $reason): void
    {
        $secret = config('aicore.chatom.community_credential');
        $response = $this->postJson('/internal/v1/chat-transcript/authority', (new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'ai', 'id' => $this->school, 'purpose' => 'chat_transcript.authority'],
            actorCredential: $this->family['student']['credential']))->envelope([
                'channel_ref' => $this->channel, 'subject_ref' => self::STUDENT, 'purpose' => $purpose,
            ], false), ['Authorization' => 'Bearer '.$secret]);
        self::assertSame(403, $response->status(), $response->getContent());
        self::assertSame($reason, $response->json('details.0.reason'));
        self::assertNull($response->json('data.result.consent_ref'));
        self::assertNull($response->json('data.result.disclosure_policy_ref'));
    }

    private function write(string $action, array $changes = []): array
    {
        $request = array_replace(['actor_id' => $this->family['parent']['id'], 'student_id' => self::STUDENT,
            'type' => 'personal_data', 'scope' => 'school', 'school_id' => $this->school, 'policy_version' => 'transcript-test.v1'], $changes);
        $reply = $this->writer->call('identity.consent.'.$action, ['request' => $request], new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => $request['school_id'] === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $request['school_id'], 'purpose' => 'consent.'.$action],
            actorCredential: $this->family['parent']['credential']));
        self::assertTrue($reply->ok(), json_encode($reply, JSON_THROW_ON_ERROR));
        self::assertFalse($reply->pending());

        return $reply->data['result'];
    }

    /** @phpstan-impure */
    private function current(ConsentService $service): ?ConsentRecord
    {
        return $service->current(self::STUDENT, 'personal_data', ConsentScope::School, $this->school);
    }

    private function identity(array $input): array
    {
        $result = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/transcript-consent.php',
            $input + ['student' => self::STUDENT, 'school' => $this->school]);
        self::assertSame('identity_runtime', $result['login']);

        return $result;
    }

    private function grant(string $caller, string $secret, array $operations): array
    {
        return ['caller' => $caller, 'sha256' => hash('sha256', $secret), 'testing' => true, 'operations' => $operations];
    }

    private function wire(string $secret, string $caller): WireClient
    {
        return new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint($caller, 'identity', $this->identityUrl, $secret, testing: true));
    }

    private function calls(): array
    {
        $file = dirname(__DIR__, 6).'/apps/identity/storage/framework/testing/runs/'.getenv('TEST_RUN_ID').'/transcript-consent-http.jsonl';

        return is_file($file) ? array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($file, FILE_IGNORE_NEW_LINES)) : [];
    }

    private function unavailable(callable $operation): void
    {
        try {
            $operation();
            self::fail('Current owner authority must fail closed.');
        } catch (CapabilityUnavailable) {
            $this->addToAssertionCount(1);
        }
    }
}
