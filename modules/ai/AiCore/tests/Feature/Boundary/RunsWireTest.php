<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Infrastructure\Clients\Identity\HttpActorPrincipal;
use AiCore\Tests\Support\AiWireFixture;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\InteractiveWorld;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RunsWireTest extends ServiceTestCase
{
    use AiWireFixture, CommittedRunDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWire();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    public function test_reads_status_flags_output_and_safe_provenance_without_disclosing_input(): void
    {
        $task = $this->task(['status' => AiTaskStatus::Completed, 'model' => 'fake-model']);
        $this->scope(fn () => AiTaskPayload::factory()->create(['ai_task_id' => $task->id, 'input' => ['prompt' => 'private prompt'], 'output' => ['proposal' => 'ok']]));
        $response = $this->wire('runs.read', ['task_ids' => [$task->id], 'include' => ['status', 'flags', 'output', 'provenance']]);
        $response->assertOk()->assertJsonPath('data.runs.0.status', 'completed')->assertJsonPath('data.runs.0.attested', true)
            ->assertJsonPath('data.runs.0.output.proposal', 'ok')->assertJsonPath('data.runs.0.provenance.prompt_hash', hash('sha256', 'private prompt'))
            ->assertJsonPath('data.runs.0.provenance.summary.model', 'fake-model');
        self::assertStringNotContainsString('private prompt', $response->getContent());
        $this->wire('runs.read', ['task_ids' => [$task->id], 'include' => ['status']])->assertOk()
            ->assertJsonPath('data.runs.0.output', null)->assertJsonPath('data.runs.0.provenance', null);
    }

    public function test_batched_reads_keep_requested_order_and_latest_payload_of_each_authorized_task(): void
    {
        $first = $this->task(['status' => AiTaskStatus::Completed]);
        $second = $this->task(['status' => AiTaskStatus::Completed]);
        $this->scope(function () use ($first, $second): void {
            foreach ([$first, $second] as $task) {
                AiTaskPayload::factory()->create(['ai_task_id' => $task->id, 'input' => ['prompt' => 'old'], 'output' => ['version' => 'old'], 'created_at' => now()->subMinute()]);
                AiTaskPayload::factory()->create(['ai_task_id' => $task->id, 'input' => ['prompt' => $task->id], 'output' => ['version' => $task->id], 'created_at' => now()]);
            }
        });
        $response = $this->wire('runs.read', ['task_ids' => [strtoupper($second->id), $first->id], 'include' => ['output', 'provenance']]);
        $response->assertOk()->assertJsonPath('data.runs.0.task_id', $second->id)->assertJsonPath('data.runs.1.task_id', $first->id)
            ->assertJsonPath('data.runs.0.output.version', $second->id)->assertJsonPath('data.runs.1.output.version', $first->id)
            ->assertJsonPath('data.runs.0.provenance.prompt_hash', hash('sha256', $second->id))
            ->assertJsonPath('data.runs.1.provenance.prompt_hash', hash('sha256', $first->id));
        $foreignSchool = (string) Str::uuid7();
        $foreign = $this->scope(fn () => AiTask::factory()->create(['agent_id' => $first->agent_id, 'agent_code' => $first->agent_code, 'school_id' => $foreignSchool, 'initiated_by' => $this->actor]), $foreignSchool);
        $this->wire('runs.read', ['task_ids' => [$first->id, $foreign->id], 'include' => ['output', 'provenance']])->assertNotFound()->assertJsonMissingPath('data');
    }

    public function test_read_and_decide_require_distinct_principal_operations_in_the_same_school(): void
    {
        $task = $this->task();
        $read = ['task_ids' => [$task->id], 'include' => ['status']];
        $operation = (string) Str::uuid7();
        $this->principal->authorization = ['school_id' => $this->school, 'operations' => ['ai.runs.read']];
        $this->wire('runs.read', $read)->assertOk();
        $this->decide($task, 'cancel', $operation)->assertForbidden();
        self::assertSame(0, DB::table('ai_wire_commands')->count());
        $this->principal->authorization['operations'] = ['ai.runs.decide'];
        $this->wire('runs.read', $read)->assertForbidden();
        $this->decide($task, 'cancel', $operation)->assertOk();
        $this->principal->authorization['operations'] = [];
        $this->decide($task, 'cancel', $operation, 'actor-renewed')->assertForbidden();
        $this->principal->authorization = ['school_id' => (string) Str::uuid7(), 'operations' => ['ai.runs.read']];
        $this->wire('runs.read', $read)->assertForbidden();
        self::assertSame(array_map(fn (string $op): array => [$this->school, 'ai.runs.'.$op],
            ['read', 'decide', 'read', 'decide', 'decide', 'read']), $this->principal->contexts);
        self::assertSame(1, DB::table('ai_wire_commands')->count());
    }

    public function test_batch_and_scope_authority_fail_closed(): void
    {
        $own = $this->task();
        $foreign = $this->task(['initiated_by' => (string) Str::uuid7()]);
        $this->wire('runs.read', ['task_ids' => [$own->id, $foreign->id], 'include' => ['status']])->assertForbidden()->assertJsonMissingPath('data');
        $this->wire('runs.read', ['task_ids' => [$own->id], 'include' => ['status']], scope: [
            'type' => 'school', 'owner' => 'ai', 'id' => (string) Str::uuid7(), 'purpose' => 'runs.read',
        ])->assertNotFound();
        $this->wire('runs.read', ['task_ids' => [$own->id], 'include' => ['status']], scope: [
            'type' => 'school', 'owner' => 'school', 'id' => $this->school, 'purpose' => 'runs.read',
        ])->assertForbidden();
    }

    public function test_read_hides_unpaid_output_and_provenance_and_revoked_attestation(): void
    {
        $unpaid = $this->task(['status' => AiTaskStatus::Completed, 'credits_cost' => '1.0000', 'reservation_id' => (string) Str::uuid7()]);
        $student = (string) Str::uuid7();
        $revoked = $this->task(['status' => AiTaskStatus::Completed, 'student_id' => $student]);
        InteractiveWorld::world()->consent($this->actor, $student, $this->school, 'personal_data', false);
        $this->scope(fn () => AiTaskPayload::factory()->create(['ai_task_id' => $unpaid->id, 'output' => ['paid' => 'private']]));
        $this->wire('runs.read', ['task_ids' => [$unpaid->id, $revoked->id], 'include' => ['output', 'flags', 'provenance']])->assertOk()
            ->assertJsonPath('data.runs.0.output', null)->assertJsonPath('data.runs.0.provenance', null)
            ->assertJsonPath('data.runs.0.attested', false)->assertJsonPath('data.runs.1.attested', false);
    }

    public function test_confirm_is_atomic_replays_with_renewed_credential_and_never_writes_foreign_truth(): void
    {
        $task = $this->task(['status' => AiTaskStatus::AwaitingConfirmation]);
        $operation = (string) Str::uuid7();
        DB::enableQueryLog();
        $first = $this->decide($task, id: $operation)->assertOk()->assertJsonPath('data.status', 'completed');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        foreach ($queries as $query) {
            self::assertDoesNotMatchRegularExpression('/\b(jrn_|cnt_|mod_)[a-z_]+/i', $query['query']);
        }
        $this->decide($task, id: $operation, credential: 'actor-renewed')->assertOk()
            ->assertHeader('Edufy-Idempotent-Replay', 'true')->assertExactJson($first->json());
        $this->scope(function () use ($task): void {
            self::assertSame(AiTaskStatus::Completed, $task->refresh()->status);
            self::assertSame(1, DB::table('ai_wire_commands')->count());
            self::assertSame(1, DB::table('carrier_outbox')->where('name', 'aicore.run.completed')->count());
        });
        $this->decide($task, decision: 'cancel', id: $operation)->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
    }

    public function test_replay_and_new_decision_deny_unproven_other_and_revoked_principals(): void
    {
        $task = $this->task(['status' => AiTaskStatus::AwaitingConfirmation]);
        $operation = (string) Str::uuid7();
        $this->wire('runs.decide', ['task_id' => $task->id, 'decision' => 'confirm', 'actor_id' => (string) Str::uuid7(), 'reason' => null])->assertForbidden();
        $this->wire('runs.decide', ['task_id' => $task->id, 'decision' => 'cancel', 'actor_id' => null, 'reason' => null])->assertForbidden();
        $this->decide($task, id: $operation)->assertOk();
        $this->principal->actor = (string) Str::uuid7();
        $this->decide($task, id: $operation)->assertForbidden();
        $this->principal->actor = $this->actor;
        $this->principal->allowed = false;
        $this->decide($task, id: $operation)->assertForbidden();
        self::assertSame(1, DB::table('ai_wire_commands')->count());
    }

    public function test_confirm_observes_consent_before_locks_and_rechecks_it_before_replay(): void
    {
        $student = (string) Str::uuid7();
        $task = $this->task(['status' => AiTaskStatus::AwaitingConfirmation, 'student_id' => $student]);
        $world = InteractiveWorld::world();
        $world->consent($this->actor, $student, $this->school, 'personal_data');
        $consent = \Mockery::mock(ConsentService::class);
        $consent->shouldReceive('isGranted')->twice()->andReturnUsing(function () use ($world, $student): bool {
            self::assertSame(0, DB::transactionLevel(), 'No owner IO inside the registry/FSM transaction.');

            return $world->isGranted($student, 'personal_data', $this->school);
        });
        app()->instance(ConsentService::class, $consent);
        $operation = (string) Str::uuid7();
        $this->decide($task, id: $operation)->assertOk();
        $world->consent($this->actor, $student, $this->school, 'personal_data', false);
        $this->decide($task, id: $operation)->assertForbidden();
        self::assertSame(1, DB::table('ai_wire_commands')->count());
    }

    public function test_reject_and_cancel_keep_local_rules_and_publish_once(): void
    {
        $reject = $this->task(['status' => AiTaskStatus::AwaitingConfirmation]);
        $this->decide($reject, 'reject')->assertUnprocessable();
        $operation = (string) Str::uuid7();
        $this->decide($reject, 'reject', $operation, reason: 'teacher declined')->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->decide($reject, 'reject', $operation, reason: 'teacher declined')->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
        $cancel = $this->task();
        $this->decide($cancel, 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->scope(fn () => self::assertSame(2, DB::table('carrier_outbox')->where('name', 'aicore.run.completed')->count()));
    }

    public function test_unknown_provider_outcome_cannot_be_cancelled_or_remembered_as_success(): void
    {
        $task = $this->task(['status' => AiTaskStatus::Running]);
        $this->scope(fn () => AiRunExecution::query()->create(['school_id' => $this->school, 'task_id' => $task->id,
            'agent_code' => $task->agent_code, 'prompt' => 'private', 'state' => AiRunExecution::UNCERTAIN]));
        $this->decide($task, 'cancel')->assertStatus(503)->assertJsonPath('outcome', 'unknown');
        $this->scope(function () use ($task): void {
            self::assertSame(AiTaskStatus::Running, $task->refresh()->status);
            self::assertSame(0, DB::table('ai_wire_commands')->count());
            self::assertSame(0, DB::table('carrier_outbox')->where('name', 'aicore.run.completed')->count());
        });
    }

    public function test_failure_recording_outcome_rolls_back_transition_audit_and_both_events(): void
    {
        $task = $this->task(['status' => AiTaskStatus::AwaitingConfirmation]);
        DB::statement('ALTER TABLE ai_wire_commands ADD CONSTRAINT fixture_reject_outcome CHECK (false)');
        $this->decide($task)->assertStatus(503)->assertJsonPath('outcome', 'unknown');
        $this->scope(function () use ($task): void {
            self::assertSame(AiTaskStatus::AwaitingConfirmation, $task->refresh()->status);
            self::assertSame(0, DB::table('carrier_outbox')->count());
            self::assertSame(0, DB::table('ai_wire_commands')->count());
        });
    }

    public function test_bearer_allowlist_schema_and_missing_identity_fail_before_effects(): void
    {
        $task = $this->task();
        $this->wire('runs.read', ['task_ids' => [$task->id], 'include' => ['status']], bearer: 'wrong')->assertUnauthorized();
        $this->wire('runs.read', ['task_ids' => [], 'include' => ['status']])->assertUnprocessable();
        $this->wire('runs.read', ['task_ids' => array_fill(0, 101, $task->id), 'include' => ['status']])->assertUnprocessable();
        $this->wire('runs.read', ['task_ids' => [$task->id], 'include' => ['input']])->assertUnprocessable();
        config(['aicore.wire.credentials.0.operations' => ['ai.agents.read']]);
        app()->forgetInstance(CredentialStore::class);
        app()->forgetInstance(WireKernel::class);
        $this->decide($task, 'cancel')->assertForbidden();
        config(['aicore.wire.credentials.0.operations' => ['ai.runs.decide', 'ai.runs.read', 'ai.agents.read']]);
        app()->forgetInstance(CredentialStore::class);
        app()->forgetInstance(WireKernel::class);
        app()->instance(ActorPrincipal::class, new HttpActorPrincipal(null));
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $this->decide($task, 'cancel')->assertStatus(503);
        self::assertSame(0, DB::table('ai_wire_commands')->count());
    }

    public function test_each_consumer_needs_its_own_explicit_operation_grant(): void
    {
        $task = $this->task();
        foreach (['school', 'content', 'moderation'] as $caller) {
            config(['aicore.wire.credentials' => [[
                'caller' => $caller, 'sha256' => hash('sha256', $this->bearer), 'testing' => true, 'operations' => [],
            ]]]);
            app()->forgetInstance(CredentialStore::class);
            app()->forgetInstance(WireKernel::class);
            foreach (app('router')->getRoutes() as $route) {
                $route->flushController();
            }
            $this->wire('runs.read', ['task_ids' => [$task->id], 'include' => ['flags']])
                ->assertForbidden()->assertJsonMissingPath('data');
            config(['aicore.wire.credentials.0.operations' => ['ai.runs.read']]);
            app()->forgetInstance(CredentialStore::class);
            app()->forgetInstance(WireKernel::class);
            foreach (app('router')->getRoutes() as $route) {
                $route->flushController();
            }
            $this->wire('runs.read', ['task_ids' => [$task->id], 'include' => ['flags']])
                ->assertOk()->assertJsonPath('data.runs.0.task_id', $task->id);
            $this->decide($task, 'cancel')->assertForbidden();
        }
        self::assertSame(0, DB::table('ai_wire_commands')->count());
        $this->scope(fn () => self::assertSame(AiTaskStatus::Queued, $task->refresh()->status));
    }
}
