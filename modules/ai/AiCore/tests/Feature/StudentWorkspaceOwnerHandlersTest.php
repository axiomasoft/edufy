<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature;

use AiCore\Application\Lessons\SessionLearningContext;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Application\Voice\CoordinateLiveVoiceContinuity;
use AiCore\Contracts\Voice\LiveVoiceContinuityPort;
use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Infrastructure\Voice\DatabaseLiveVoiceContinuity;
use AiCore\Presentation\Internal\StudentWorkspaceHandlers;
use AiCore\Tests\Support\AiWireFixture;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\ErasureRequests;
use AiCore\Tests\Support\InteractiveWorld;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Testing\TestResponse;

final class StudentWorkspaceOwnerHandlersTest extends ServiceTestCase
{
    use AiWireFixture;
    use CommittedRunDatabase;

    private bool $contextIdentityUnavailable = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWire();
        $world = InteractiveWorld::world();
        $world->enroll($this->school, $this->actor);
        $world->consent($this->actor, $this->actor, $this->school, 'personal_data');
        ErasureRequests::bind();
        $identity = new WireClient(app(ContractCatalog::class), new OwnerEndpoint('ai', 'identity', 'https://identity.test',
            str_repeat('secret', 8), testing: true), http: new Client(['handler' => function ($request) {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame(['audience' => 'ai'], $body['payload']);
                if ($this->contextIdentityUnavailable) {
                    return Create::promiseFor(new Response(503));
                }

                return Create::promiseFor(new Response(200, [], json_encode([
                    'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                    'data' => ['result' => ['account_id' => $this->principal->actor, 'session_revision' => 1,
                        'principal_revision' => 1, 'expires_at' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z')]],
                ], JSON_THROW_ON_ERROR)));
            }]));
        app()->instance(SessionLearningContext::class, new SessionLearningContext(
            app(TenantContext::class), app(SchoolMembershipReader::class), $world, new PrincipalClient($identity),
        ));
        $operations = array_map(static fn (string $path): string => 'ai.'.str_replace(['-', '/'], ['_', '.'], $path),
            array_keys(StudentWorkspaceHandlers::OPERATIONS));
        config(['aicore.wire.credentials' => [[
            'caller' => 'student', 'sha256' => hash('sha256', $this->bearer), 'testing' => true,
            'operations' => [...$operations, 'ai.runs.request'],
        ]]]);
    }

    public function test_session_and_turn_reads_are_bound_to_the_current_student_and_school(): void
    {
        $session = $this->seededSession();
        $this->callOwner('ai.learning_sessions.list', ['school_id' => $this->school])
            ->assertOk()->assertJsonPath('data.result.sessions.0.session_id', $session);
        $this->callOwner('ai.learning_sessions.read', ['session_id' => $session])
            ->assertOk()->assertJsonPath('data.result.state', 'ready');
        $this->callOwner('ai.turns.list', ['session_id' => $session])->assertOk()->assertJsonPath('data.result.turns', []);
        $this->callOwner('ai.voice.transcript', ['session_id' => $session])->assertOk()
            ->assertJsonPath('data.result.heard_text', null)->assertJsonPath('data.result.heard_certainty', 'unknown');
        $this->callOwner('ai.learning_sessions.list', ['school_id' => CallContext::uuid()])->assertForbidden();
        $this->principal->actor = CallContext::uuid();
        InteractiveWorld::world()->enroll($this->school, $this->principal->actor);
        InteractiveWorld::world()->consent($this->principal->actor, $this->principal->actor, $this->school, 'personal_data');
        $this->callOwner('ai.learning_sessions.read', ['session_id' => $session])->assertNotFound();
    }

    public function test_run_requests_handler_accepts_the_serialized_student_tutor_turn_and_status_reconciles_it(): void
    {
        $session = $this->seededSession();
        $op = CallContext::uuid();
        $revision = $this->callOwner('ai.learning_sessions.read', ['session_id' => $session])->json('data.result.selection_revision');
        $payload = ['request' => [
            'agent_code' => AgentCode::StudentTutorTurn->value, 'school_id' => $this->school, 'service_context' => 'school_lesson',
            'external_session_id' => $session, 'initiated_by' => $this->actor,
            'input' => ['session_id' => $session, 'message_text' => 'Why?', 'turn_sequence' => 1,
                'selection_revision' => $revision, 'body_digest' => hash('sha256', 'Why?')],
        ]];
        $task = $this->callOwner('ai.runs.request', $payload, $op)->assertAccepted()->json('data.result.task_id');
        $this->callOwner('ai.turns.status', ['session_id' => $session, 'target_operation_id' => $op])->assertOk()
            ->assertJsonPath('data.result.task_id', $task)->assertJsonPath('data.result.turn_sequence', 1);
        $payload['request']['service_context'] = 'tutor_workspace';
        $this->callOwner('ai.runs.request', $payload)->assertForbidden();
        $this->principal->actor = CallContext::uuid();
        $payload['request']['initiated_by'] = $this->principal->actor;
        $payload['request']['service_context'] = 'home_homework';
        $this->callOwner('ai.runs.request', $payload)->assertForbidden();
    }

    public function test_runtime_continuation_checks_the_revision_and_replays_its_receipt(): void
    {
        $session = $this->seededSession();
        $op = CallContext::uuid();
        $revision = $this->callOwner('ai.learning_sessions.read', ['session_id' => $session])->json('data.result.selection_revision');
        $payload = ['session_id' => $session, 'selection_revision' => $revision, 'expected_turn_sequence' => 1];
        $this->callOwner('ai.turns.continue', $payload, $op)->assertOk()->assertJsonPath('data.result.writable', true);
        $this->callOwner('ai.turns.continue', $payload, $op)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
        $this->callOwner('ai.turns.continue', [...$payload, 'expected_turn_sequence' => 9])->assertConflict();
    }

    public function test_create_retries_context_initialization_on_the_original_session(): void
    {
        $operation = CallContext::uuid();
        $payload = $this->sessionPayload();
        $this->contextIdentityUnavailable = true;
        $this->callOwner('ai.learning_sessions.create', $payload, $operation)->assertServiceUnavailable();
        $sessions = fn () => AiSession::query()->where('ai_sessions.school_id', $this->school)->where('student_id', $this->actor);
        $first = $this->scope(fn () => $sessions()->sole());
        self::assertSame(0, $first->learning_context_revision);

        $this->contextIdentityUnavailable = false;
        $this->callOwner('ai.learning_sessions.create', [...$payload,
            'context_payload' => [...$payload['context_payload'], 'goal' => 'Changed goal'],
        ], $operation)->assertConflict();
        $this->callOwner('ai.learning_sessions.create', $payload, $operation)->assertOk()
            ->assertJsonPath('data.result.session_id', $first->id)
            ->assertJsonPath('data.result.learning_context_revision', 1);
        $this->callOwner('ai.learning_sessions.create', $payload, $operation)->assertOk()
            ->assertHeader('Edufy-Idempotent-Replay', 'true');
        self::assertSame(1, $this->scope(fn () => $sessions()->count()));
    }

    public function test_live_voice_commands_use_the_persistent_binding_and_preserve_unknown_heard_text(): void
    {
        $session = $this->seededSession();
        InteractiveWorld::world()->consent($this->actor, $this->actor, null, 'voice_processing');
        $external = $this->mock(VoiceSessionPort::class);
        $external->shouldReceive('open')->twice()->withArgs(
            fn (VoiceSessionRequest $request): bool => $request->sessionId === $session && $request->serviceContext === 'home_homework',
        )->andReturnUsing(fn (VoiceSessionRequest $request): VoiceSessionHandle => new VoiceSessionHandle('loqum-voice-test', $request->hostContext()));
        $external->shouldReceive('close')->once()->withArgs(
            fn (VoiceSessionHandle $handle): bool => $handle->externalSessionId === 'loqum-voice-test' && $handle->hostContext['session_id'] === $session,
        );
        self::assertInstanceOf(DatabaseLiveVoiceContinuity::class, app(LiveVoiceContinuityPort::class));

        $operation = CallContext::uuid();
        $payload = ['session_id' => $session, 'service_context' => 'home_homework', 'body_digest' => hash('sha256', 'utterance'),
            'utterance_payload' => ['input_key' => 'input-1', 'input_item_id' => 'audio-1',
                'audio_hash' => 'sha-256:'.hash('sha256', 'audio'), 'auth_revision' => 1, 'context_revision' => 1,
                'final_segments' => [['event_id' => 'stt-1', 'position' => 0, 'text' => 'Why?']]]];
        $result = $this->callOwner('ai.voice.utterance', $payload, $operation)->assertOk()
            ->assertJsonPath('data.result.state', 'finalized')->assertJsonPath('data.result.heard_text', null)->json('data.result');
        self::assertNotNull($result['turn_id']);
        self::assertArrayNotHasKey('generation_epoch', $result);
        $binding = $this->scope(fn () => app(CoordinateLiveVoiceContinuity::class)->bindPlayoutBeforeTts(
            schoolId: $this->school, sessionId: $session, utteranceId: $result['utterance_id'], bindingKey: $result['binding_key'],
            responseRef: $result['turn_id'], responseVersion: 1, responseHash: 'sha-256:'.hash('sha256', 'Answer'),
            mediaItemId: 'media-1', durationMs: 800, textLengthCodepoints: 6, plannedText: 'Answer',
            authRevision: 1, contextRevision: 1,
        ));
        self::assertSame(1, $binding->generationEpoch);
        $playout = ['session_id' => $session, 'body_digest' => hash('sha256', 'playout'), 'playout_event' => [
            'utterance_id' => $result['utterance_id'], 'binding_key' => $result['binding_key'], 'receipt_key' => 'receipt-1',
            'kind' => 'played', 'portions' => [['start' => 0, 'end' => 400]], 'generation_epoch' => $binding->generationEpoch,
            'closure_revision' => $binding->closureRevision, 'revision' => 1,
        ]];
        $this->callOwner('ai.voice.playout', $playout)->assertOk()->assertJsonPath('data.result.acknowledged', true);
        $this->callOwner('ai.voice.utterance', $payload, $operation)->assertOk()
            ->assertHeader('Edufy-Idempotent-Replay', 'true')->assertJson(['data' => ['result' => $result]]);
        $this->callOwner('ai.voice.utterance', $payload)->assertOk()
            ->assertJson(['data' => ['result' => $result]])->assertJsonPath('data.result.generation_epoch', 1);
        $this->callOwner('ai.voice.transcript', ['session_id' => $session])->assertOk()
            ->assertJsonPath('data.result.segments', [['kind' => 'playout', 'playout_kind' => 'played', 'offset_ms' => null, 'text' => null]])
            ->assertJsonPath('data.result.heard_certainty', 'unknown');
        InteractiveWorld::world()->consent($this->actor, $this->actor, null, 'voice_processing', granted: false);
        $this->callOwner('ai.voice.revoke', ['session_id' => $session, 'target_key' => $session,
            'reason' => 'consent_withdrawn', 'expected_revision' => 0, 'body_digest' => hash('sha256', 'revoke'),
        ])->assertOk()->assertJsonPath('data.result.revoked', true);
        $this->callOwner('ai.voice.transcript', ['session_id' => $session])->assertOk()->assertJsonPath('data.result.segments', []);
    }

    private function seededSession(): string
    {
        $result = $this->callOwner('ai.learning_sessions.create', $this->sessionPayload())->assertOk()->json('data.result.session_id');
        self::assertTrue($this->scope(fn () => AiSession::query()->whereKey($result)->exists()));

        return $result;
    }

    private function sessionPayload(): array
    {
        $topic = InteractiveWorld::world()->topic();

        return [
            'school_id' => $this->school, 'service_context' => 'school_lesson', 'topic_id' => $topic->topicKey,
            'context_payload' => ['version' => 1, 'goal' => 'Understand the topic', 'mode' => 'guide', 'checkpoint' => null, 'next_step' => null],
        ];
    }

    private function callOwner(string $operation, array $payload, ?string $id = null): TestResponse
    {
        $contract = app(ContractCatalog::class)->operation($operation);
        $context = new CallContext($id ?? CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'ai', 'id' => $this->school, 'purpose' => substr($operation, 3),
        ], actorCredential: 'actor-v1');

        return $this->postJson($contract->path, $context->envelope($payload, $contract->isCommand()), [
            'Authorization' => 'Bearer '.$this->bearer,
        ]);
    }
}
