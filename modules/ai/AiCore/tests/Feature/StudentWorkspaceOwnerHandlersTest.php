<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature;

use AiCore\Application\Lessons\SessionLearningContext;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Sessions\Models\AiSession;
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
        $this->call('ai.learning_sessions.list', ['school_id' => $this->school])
            ->assertOk()->assertJsonPath('data.result.sessions.0.session_id', $session);
        $this->call('ai.learning_sessions.read', ['session_id' => $session])
            ->assertOk()->assertJsonPath('data.result.state', 'ready');
        $this->call('ai.turns.list', ['session_id' => $session])->assertOk()->assertJsonPath('data.result.turns', []);
        $this->call('ai.voice.transcript', ['session_id' => $session])->assertOk()
            ->assertJsonPath('data.result.heard_text', null)->assertJsonPath('data.result.heard_certainty', 'unknown');
        $this->call('ai.learning_sessions.list', ['school_id' => CallContext::uuid()])->assertForbidden();
        $this->principal->actor = CallContext::uuid();
        InteractiveWorld::world()->enroll($this->school, $this->principal->actor);
        InteractiveWorld::world()->consent($this->principal->actor, $this->principal->actor, $this->school, 'personal_data');
        $this->call('ai.learning_sessions.read', ['session_id' => $session])->assertNotFound();
    }

    public function test_run_requests_handler_accepts_the_serialized_student_tutor_turn_and_status_reconciles_it(): void
    {
        $session = $this->seededSession();
        $op = CallContext::uuid();
        $revision = $this->call('ai.learning_sessions.read', ['session_id' => $session])->json('data.result.selection_revision');
        $payload = ['request' => [
            'agent_code' => AgentCode::StudentTutorTurn->value, 'school_id' => $this->school, 'service_context' => 'school_lesson',
            'external_session_id' => $session, 'initiated_by' => $this->actor,
            'input' => ['session_id' => $session, 'message_text' => 'Why?', 'turn_sequence' => 1,
                'selection_revision' => $revision, 'body_digest' => hash('sha256', 'Why?')],
        ]];
        $task = $this->call('ai.runs.request', $payload, $op)->assertAccepted()->json('data.result.task_id');
        $this->call('ai.turns.status', ['session_id' => $session, 'target_operation_id' => $op])->assertOk()
            ->assertJsonPath('data.result.task_id', $task)->assertJsonPath('data.result.turn_sequence', 1);
        $payload['request']['service_context'] = 'tutor_workspace';
        $this->call('ai.runs.request', $payload)->assertForbidden();
        $this->principal->actor = CallContext::uuid();
        $payload['request']['initiated_by'] = $this->principal->actor;
        $payload['request']['service_context'] = 'home_homework';
        $this->call('ai.runs.request', $payload)->assertForbidden();
    }

    public function test_runtime_continuation_checks_the_revision_and_replays_its_receipt(): void
    {
        $session = $this->seededSession();
        $op = CallContext::uuid();
        $revision = $this->call('ai.learning_sessions.read', ['session_id' => $session])->json('data.result.selection_revision');
        $payload = ['session_id' => $session, 'selection_revision' => $revision, 'expected_turn_sequence' => 1];
        $this->call('ai.turns.continue', $payload, $op)->assertOk()->assertJsonPath('data.result.writable', true);
        $this->call('ai.turns.continue', $payload, $op)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
        $this->call('ai.turns.continue', [...$payload, 'expected_turn_sequence' => 9])->assertConflict();
    }

    private function seededSession(): string
    {
        $topic = InteractiveWorld::world()->topic();
        $result = $this->call('ai.learning_sessions.create', [
            'school_id' => $this->school, 'service_context' => 'school_lesson', 'topic_id' => $topic->topicKey,
            'context_payload' => ['version' => 1, 'goal' => 'Understand the topic', 'mode' => 'guide', 'checkpoint' => null, 'next_step' => null],
        ])->assertOk()->json('data.result.session_id');
        self::assertTrue($this->scope(fn () => AiSession::query()->whereKey($result)->exists()));

        return $result;
    }

    private function call(string $operation, array $payload, ?string $id = null): TestResponse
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
