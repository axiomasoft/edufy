<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Workspace\LearningContextPayload;
use App\Workspace\StudentActorProof;
use App\Workspace\StudentAssistedProcessRelayPort;
use App\Workspace\StudentTextJourneyRelayPort;
use App\Workspace\StudentVoiceContinuityRelayPort;
use App\Workspace\StudentWorkspaceRelayPort;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

final class StudentBffCommerceAiAndRealtimeTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const ACTOR = '01920000-0000-7000-8000-000000000002';

    private const SESSION = '01920000-0000-7000-8000-000000000010';

    private const COOKIE = 'encryptedIdentitySession';

    private const DIGEST = '1111111111111111111111111111111111111111111111111111111111111111';

    private ContractCatalog $catalog;

    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->catalog = new ContractCatalog(dirname(__DIR__, 4).'/contracts');
        config([
            'student.auth_enabled' => true, 'student.identity_url' => 'https://identity.test',
            'student.identity_service_credential' => str_repeat('secret', 8),
        ]);
        $this->withCredentials()->withUnencryptedCookie('identity_session', self::COOKIE)->withHeader('X-CSRF-TOKEN', 'issuedCsrf');
        Http::fake(function ($request) {
            $audience = $request['payload']['audience'];
            $expires = now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z');
            $result = str_ends_with($request->url(), '/exchange')
                ? ['actor_credential' => self::token($audience), 'expires_at' => $expires]
                : ['account_id' => self::ACTOR, 'expires_at' => $expires, 'session_revision' => 1, 'principal_revision' => 1];
            if (str_ends_with($request->url(), '/exchange')) {
                self::assertSame('identity_session='.self::COOKIE, $request->header('Cookie')[0]);
                self::assertSame('issuedCsrf', $request->header('X-CSRF-TOKEN')[0]);
            } else {
                self::assertSame(self::token($audience), $request['actor_credential']);
            }

            return Http::response(['status' => 'done', 'data' => ['result' => $result]], 200, [
                'Set-Cookie' => 'identity_session='.self::COOKIE.'; Path=/; Secure; HttpOnly; SameSite=Lax',
            ]);
        });
        foreach (['ai', 'commerce', 'community', 'school', 'identity'] as $owner) {
            $this->app->instance('student.wire.'.$owner, new WireClient($this->catalog,
                new OwnerEndpoint('student', $owner, 'https://'.$owner.'.test', str_repeat('secret', 8), testing: true),
                http: new Client(['handler' => $this->owner(...)])));
        }
    }

    public function test_entitlements_preserve_owner_minor_unit_wallets_and_resolve_the_account(): void
    {
        $response = $this->getJson('/student-api/v1/entitlements?school_id='.self::SCHOOL)->assertOk()
            ->assertJsonPath('wallets.school_lesson', [
                'unit' => 'credit', 'scale' => 4, 'available_credits_minor' => '120000', 'reserved_credits_minor' => '25000',
                'included_remaining_minor' => '100000', 'topup_remaining_minor' => '20000', 'overage_ux_mode' => 'hard_stop',
            ])
            ->assertJsonPath('wallets.home_homework.reserved_credits_minor', '0');
        self::assertSame('hard_stop', $response->json()['evaluated_attributes']['ai.credits']['overage_ux_mode']);
        self::assertSame(['commerce.entitlements.check_many', 'commerce.credit_accounts.resolve'], array_keys($this->calls));
        self::assertSame(['school_lesson', 'home_homework'], $this->calls['commerce.entitlements.check_many']['payload']['service_contexts']);
    }

    public function test_checkout_uses_the_action_url_on_the_corresponding_owner_order(): void
    {
        $this->postJson('/student-api/v1/store/checkout', [
            'school_id' => self::SCHOOL, 'cart_id' => self::SESSION, 'expected_total_minor' => 5000,
        ])->assertOk()->assertJsonPath('action_url', 'https://pay.example.test/checkout');
        self::assertSame(['commerce.storefront.checkout', 'commerce.storefront.orders'], array_keys($this->calls));
    }

    public function test_ai_service_context_is_forwarded_and_owner_denials_are_preserved(): void
    {
        $body = ['school_id' => self::SCHOOL, 'agent_code' => 'student_tutor_turn', 'input' => ['message_text' => 'Why?']];
        $this->postJson('/student-api/v1/ai/runs', $body + ['service_context' => 'school_lesson'])->assertAccepted();
        self::assertSame('school_lesson', $this->calls['ai.runs.request']['payload']['request']['service_context']);
        foreach (['home_homework', 'tutor_workspace'] as $context) {
            $this->postJson('/student-api/v1/ai/runs', $body + ['service_context' => $context])->assertForbidden();
            self::assertSame($context, $this->calls['ai.runs.request']['payload']['request']['service_context']);
        }
        $this->postJson('/student-api/v1/ai/runs', $body + ['service_context' => 'unknown'])->assertUnprocessable();
    }

    public function test_realtime_returns_the_owner_signature_and_preserves_a_foreign_channel_denial(): void
    {
        $request = ['school_id' => self::SCHOOL, 'socket_id' => '123.456', 'channel_name' => 'private-school-channel'];
        $this->postJson('/student-api/v1/realtime/auth', $request)->assertOk()
            ->assertExactJson(['auth' => 'community_key:'.str_repeat('a', 64)]);
        self::assertSame(['tenant_key' => 'school:'.self::SCHOOL, 'socket_id' => '123.456', 'channel_name' => 'private-school-channel'],
            $this->calls['community.realtime.authorize_channel']['payload']);
        $this->postJson('/student-api/v1/realtime/auth', [...$request, 'channel_name' => 'private-foreign-tenant'])->assertForbidden();
    }

    public function test_browser_turn_and_utterance_forward_the_selected_service_context(): void
    {
        $this->withAiWorkspaceProof();
        $path = '/student-api/v1/learning-sessions/'.self::SESSION;
        $turn = ['operation_id' => CallContext::uuid(), 'school_id' => self::SCHOOL, 'selection_revision' => '1',
            'turn_sequence' => 1, 'message_text' => 'Why?'];
        $utterance = (array) $this->catalog->operation('ai.voice.utterance')->examples['request']->payload->utterance_payload
            + ['operation_id' => CallContext::uuid(), 'school_id' => self::SCHOOL];

        foreach ([
            ['/turns', $turn, 'ai.runs.request', 'request', 'input'],
            ['/voice/utterances', $utterance, 'ai.voice.utterance', null, null],
        ] as [$endpoint, $payload, $operation, $nested, $digestContainer]) {
            $this->postJson($path.$endpoint, $payload)->assertSuccessful();
            $school = $this->calls[$operation]['payload'];
            $read = static fn (array $body): array => $nested === null ? $body : $body[$nested];
            $digest = static fn (array $body): string => ($digestContainer === null ? $body : $body[$digestContainer])['body_digest'];
            self::assertSame('school_lesson', $read($school)['service_context']);
            $this->postJson($path.$endpoint, $payload + ['service_context' => 'school_lesson'])->assertSuccessful();
            self::assertSame($school, $this->calls[$operation]['payload']);
            $this->postJson($path.$endpoint, $payload + ['service_context' => 'home_homework'])->assertSuccessful();
            $home = $read($this->calls[$operation]['payload']);
            self::assertSame('home_homework', $home['service_context']);
            self::assertNotSame($digest($read($school)), $digest($home));
            $this->postJson($path.$endpoint, $payload + ['service_context' => 'tutor_workspace'])->assertUnprocessable();
        }
    }

    public function test_browser_can_confirm_the_school_rsvp_proposal(): void
    {
        $this->withAiWorkspaceProof();
        $path = '/student-api/v1/assisted-processes/'.self::SESSION;
        $context = ['school_id' => self::SCHOOL, 'process_kind' => 'assembly', 'audience' => 'student'];
        $response = $this->getJson($path.'?'.http_build_query($context))->assertOk()
            ->assertJsonPath('proposal.action_id', 'confirm_rsvp')
            ->assertJsonPath('proposal.proposal_digest', self::DIGEST)
            ->assertJsonPath('proposal.action_payload', ['participant_rsvp' => 'confirmed']);
        $action = $context + ['operation_id' => CallContext::uuid(), 'fact_revision' => $response->json('fact_revision')]
            + array_intersect_key($response->json('proposal'), array_flip(['action_id', 'proposal_digest', 'action_payload']));
        $this->postJson($path.'/actions', $action)->assertOk()->assertJsonPath('state', 'action_confirmed');
        self::assertSame($action['action_payload'], $this->calls['school.assisted_processes.act']['payload']['action_payload']);
        $this->postJson($path.'/actions', [...$action, 'action_payload' => ['participant_rsvp' => 'declined']])->assertUnprocessable();
    }

    private function withAiWorkspaceProof(): void
    {
        $this->withSession(['identity_proof' => [
            'audience' => 'ai', 'credential' => self::token('ai'), 'account_id' => self::ACTOR,
            'cookie_hash' => hash('sha256', self::COOKIE), 'expires_at' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z'),
        ]]);
    }

    public function test_default_implementations_send_the_table_operations_and_a_closed_tutor_turn_request(): void
    {
        $request = $this->app['request'];
        $request->cookies->set('identity_session', self::COOKIE);
        $request->headers->set('X-CSRF-TOKEN', 'issuedCsrf');
        $request->setLaravelSession($this->app['session.store']);
        $request->session()->put('student_wire.sessions.'.self::SESSION, self::SCHOOL);
        $proof = new StudentActorProof('ai', self::token('ai'), now()->addHour()->toIso8601String(), hash('sha256', self::COOKIE), self::ACTOR);

        $workspace = $this->app->make(StudentWorkspaceRelayPort::class);
        $context = new LearningContextPayload('Learn', 'guide', null, null);
        $op = CallContext::uuid();
        $this->assertRelay('commerce.entitlements.check_many', $workspace->readContext($proof, ['school_id' => self::SCHOOL]));
        self::assertSame(['school.actor_context.resolve', 'school.structure.read', 'commerce.entitlements.check_many'], array_keys($this->calls));
        $this->assertRelay('ai.learning_sessions.list', $workspace->discoverSessions($proof, ['school_id' => self::SCHOOL]));
        $this->assertRelay('ai.learning_sessions.create', $workspace->startSession($proof, $op, [
            'school_id' => self::SCHOOL, 'topic_id' => 'math', 'selection_revision' => '1', 'context' => $context,
        ], self::DIGEST));
        $this->assertRelay('ai.learning_sessions.read', $workspace->readSession($proof, self::SESSION, '1'));
        $this->assertRelay('ai.learning_sessions.update_context', $workspace->updateContext($proof, self::SESSION, $op, 1, '1', $context, self::DIGEST));
        $this->assertRelay('ai.learning_sessions.reconcile', $workspace->reconcile($proof, self::SESSION, $op));
        $this->assertRelay('ai.learning_sessions.continue', $workspace->continueTerminalSession($proof, self::SESSION, $op, '1'));
        $this->assertRelay('ai.learning_sessions.handoff', $workspace->requestHandoff($proof, self::SESSION, $op, '1', 'Why?', self::DIGEST));
        $this->assertRelay('ai.learning_sessions.handoff_status', $workspace->readHandoffStatus($proof, self::SESSION, $op));

        $text = $this->app->make(StudentTextJourneyRelayPort::class);
        $this->assertRelay('ai.runs.request', $text->submitTurn($proof, self::SESSION, $op, [
            'school_id' => self::SCHOOL, 'message_text' => 'Why?', 'turn_sequence' => 1, 'selection_revision' => '1', 'expected_context_revision' => 0,
        ], self::DIGEST), 202);
        $turn = $this->calls['ai.runs.request']['payload']['request'];
        self::assertSame([
            'agent_code' => 'student_tutor_turn', 'school_id' => self::SCHOOL, 'service_context' => 'school_lesson',
            'external_session_id' => self::SESSION, 'initiated_by' => self::ACTOR,
            'input' => ['session_id' => self::SESSION, 'message_text' => 'Why?', 'turn_sequence' => 1,
                'selection_revision' => '1', 'body_digest' => self::DIGEST],
        ], $turn);
        $this->assertRelay('ai.turns.list', $text->readTurnHistory($proof, self::SESSION, 0, '1'));
        $this->assertRelay('ai.turns.status', $text->readTurnStatus($proof, self::SESSION, $op));
        $this->assertRelay('ai.turns.continue', $text->continueRuntimeSession($proof, self::SESSION, $op, '1', 1));

        $voice = $this->app->make(StudentVoiceContinuityRelayPort::class);
        $utterance = (array) $this->catalog->operation('ai.voice.utterance')->examples['request']->payload->utterance_payload;
        $event = (array) $this->catalog->operation('ai.voice.playout')->examples['request']->payload->playout_event;
        $this->assertRelay('ai.voice.utterance', $voice->submitVoiceUtterance($proof, self::SESSION, $op,
            $utterance + ['school_id' => self::SCHOOL], self::DIGEST));
        $this->assertRelay('ai.voice.playout', $voice->reportPlayoutOrInterrupt($proof, self::SESSION, $op,
            $event + ['school_id' => self::SCHOOL, 'interrupted_at_ms' => 10], self::DIGEST));
        $this->assertRelay('ai.voice.revoke', $voice->revokeVoiceContinuity($proof, self::SESSION, $op, [
            'school_id' => self::SCHOOL, 'target_key' => 'voice-target', 'reason' => 'consent_withdrawn', 'expected_revision' => 1,
        ], self::DIGEST));
        self::assertArrayHasKey('identity.consent.revoke', $this->calls);
        $this->assertRelay('ai.voice.transcript', $voice->readVoiceTranscriptProjection($proof, self::SESSION));

        $assisted = $this->app->make(StudentAssistedProcessRelayPort::class);
        $this->assertRelay('school.assisted_processes.read', $assisted->readAssistedProcessView(
            $proof, self::SESSION, self::SCHOOL, 'parent_meeting', 'parent', self::ACTOR));
        $action = (array) $this->catalog->operation('school.assisted_processes.act')->examples['request']->payload;
        $this->assertRelay('school.assisted_processes.act', $assisted->confirmAssistedProcessAction($proof, self::SESSION,
            $op, $action, self::DIGEST));
        $this->assertRelay('school.assisted_processes.action_status', $assisted->reconcileAssistedProcessAction($proof, self::SESSION, $op));
        self::assertArrayNotHasKey('ai.runs.decide', $this->calls);
    }

    private function assertRelay(string $operation, array $response, int $status = 200): void
    {
        self::assertSame($status, $response['status'], $operation.' '.json_encode($response['body']));
        self::assertSame($operation, array_key_last($this->calls));
    }

    private function owner(RequestInterface $request): PromiseInterface
    {
        $owner = explode('.', $request->getUri()->getHost())[0];
        $candidate = $this->catalog->byPath($owner, $request->getUri()->getPath());
        self::assertNotNull($candidate, $request->getUri()->getPath());
        $raw = (string) $request->getBody();
        $typed = json_decode($raw, false, flags: JSON_THROW_ON_ERROR);
        if ($candidate->id === 'ai.runs.request') {
            self::assertSame([], $this->catalog->validator()->validate($typed, SchemaValidator::BASE.'ai/http/v1/runs.request.request.schema.json'));
        }
        self::assertSame(self::token($owner), $typed->actor_credential);
        $body = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $this->calls[$candidate->id] = $body;
        $payload = $body['payload'];
        if (($candidate->id === 'ai.runs.request' && ! isset($payload['request']['input']['session_id'])
                && $payload['request']['service_context'] !== 'school_lesson')
            || ($candidate->id === 'community.realtime.authorize_channel' && $payload['channel_name'] === 'private-foreign-tenant')) {
            return Create::promiseFor(new Response(403, [], json_encode([
                'code' => 'forbidden', 'operation_id' => $body['operation_id'], 'correlation_id' => $body['correlation_id'],
                'retryable' => false, 'outcome' => 'not_applied', 'details' => [],
            ], JSON_THROW_ON_ERROR)));
        }

        $response = clone $candidate->examples['response'];
        $response->operation_id = $body['operation_id'];
        $record = $response->data->result;
        switch ($candidate->id) {
            case 'school.actor_context.resolve':
                $record->memberships = [(object) [
                    'school_id' => self::SCHOOL, 'student' => true, 'parent' => false, 'positions' => [],
                    'staff' => false, 'staff_verified' => false, 'homeroom_class_ids' => [], 'teaching_class_ids' => [],
                ]];
                break;
            case 'commerce.entitlements.check_many':
                $wallet = ['unit' => 'credit', 'scale' => 4, 'available_credits_minor' => '120000', 'reserved_credits_minor' => '25000',
                    'included_remaining_minor' => '100000', 'topup_remaining_minor' => '20000', 'overage_ux_mode' => 'hard_stop'];
                $record->wallets = ['school_lesson' => $wallet, 'home_homework' => [...$wallet, 'reserved_credits_minor' => '0']];
                $record->features->{'ai.credits'}->evaluated_attributes = (object) ['overage_ux_mode' => 'hard_stop'];
                break;
            case 'commerce.storefront.checkout':
                $record->order_ids = [self::SESSION];
                break;
            case 'commerce.storefront.orders':
                $record->orders = [['id' => self::SESSION, 'number' => '42', 'payment_state' => 'pending',
                    'total_minor' => 5000, 'currency' => 'RUB', 'action_url' => 'https://pay.example.test/checkout']];
                break;
            case 'community.realtime.authorize_channel':
                $response->data->result = ['auth' => 'community_key:'.str_repeat('a', 64)];
                break;
            case 'school.assisted_processes.read':
                if ($payload['process_kind'] === 'assembly') {
                    $response->data->result = [
                        'state' => 'ready', 'process_id' => $payload['process_id'], 'process_kind' => 'assembly',
                        'audience' => 'student', 'fact_revision' => self::DIGEST, 'confirmable' => true, 'data_minimized' => true,
                        'proposal' => ['suggested_action' => 'confirm_rsvp', 'action_id' => 'confirm_rsvp',
                            'proposal_digest' => self::DIGEST, 'action_payload' => ['participant_rsvp' => 'confirmed']],
                    ];
                }
                break;
        }

        return Create::promiseFor(new Response($candidate->successStatus, [], json_encode($response, JSON_THROW_ON_ERROR)));
    }

    private static function token(string $owner): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $owner, true)), '+/', '-_'), '=');
    }
}
