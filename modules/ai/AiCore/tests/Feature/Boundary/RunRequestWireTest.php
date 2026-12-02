<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Ports\School\SchoolMembershipData;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Application\Run\ReconcileRunIntents;
use AiCore\Contracts\LlmPort;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\AiWireFixture;
use AiCore\Tests\Support\CommerceEntitlements;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\ErasureRequests;
use AiCore\Tests\Support\InteractiveWorld;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Deadline;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class RunRequestWireTest extends ServiceTestCase
{
    use AiWireFixture, CommittedRunDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWire();
        ErasureRequests::bind();
        InteractiveWorld::world()->enroll($this->school, $this->actor);
        config(['aicore.wire.credentials.0.caller' => 'content', 'aicore.wire.credentials.0.operations' => ['ai.runs.request']]);
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    public function test_short_deadline_refuses_before_reserving_or_creating_a_task(): void
    {
        AiAgent::query()->where('code', 'content_script_writer')->update(['credit_price' => '1.0000']);
        $reservations = Mockery::mock(CommerceReservations::class);
        $reservations->shouldNotReceive('reserve');
        app()->instance(CommerceReservations::class, $reservations);

        $this->withHeader(Deadline::HEADER, '500');
        $response = $this->wire('runs.request', ['request' => $this->body()]);
        $this->scope(function (): void {
            self::assertSame(0, AiTask::query()->count());
            self::assertSame(0, AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->count());
        });
        $response->assertStatus(503)
            ->assertJsonPath('code', 'unavailable')
            ->assertJsonPath('outcome', 'not_applied')
            ->assertJsonPath('details.0.reason', 'wire.deadline_exceeded')
            ->assertJsonPath('details.1.reason', 'commerce.reserve');
    }

    public function test_request_requires_principal_school_and_operation_on_every_replay(): void
    {
        $this->principal->authorization = ['school_id' => $this->school, 'operations' => ['ai.runs.request']];
        $operation = (string) Str::uuid7();
        $body = $this->body();
        $this->wire('runs.request', ['request' => $body], $operation)->assertAccepted();
        $this->principal->authorization['operations'] = [];
        $this->wire('runs.request', ['request' => $body], $operation, 'actor-renewed')->assertForbidden();
        $this->principal->authorization['operations'] = ['ai.runs.request'];
        $foreign = (string) Str::uuid7();
        $this->wire('runs.request', ['request' => [...$body, 'school_id' => $foreign]], scope: [
            'type' => 'school', 'owner' => 'ai', 'id' => $foreign, 'purpose' => 'runs.request',
        ])->assertForbidden();
        self::assertSame([[$this->school, 'ai.runs.request'], [$this->school, 'ai.runs.request'], [$foreign, 'ai.runs.request']], $this->principal->contexts);
        self::assertSame(1, DB::table('ai_run_request_admissions')->count());
        self::assertSame(1, DB::table('ai_wire_commands')->count());
    }

    public function test_request_queues_a_content_run_and_exact_replay_does_not_create_another_task(): void
    {
        $operation = (string) Str::uuid7();
        $request = $this->body();
        $this->assertAuthorityOutsideTransactions();
        $admissionLocks = 0;
        DB::listen(static function ($query) use (&$admissionLocks): void {
            if (str_contains($query->sql, 'hashtextextended(?, 6052)')) {
                $admissionLocks++;
            }
        });
        $first = $this->wire('runs.request', ['request' => $request], $operation)->assertAccepted()
            ->assertJsonPath('status', 'pending')->assertJsonPath('data.result.status', 'queued')->assertJsonPath('data.result.reused', false);
        self::assertSame(1, $admissionLocks);
        $this->wire('runs.request', ['request' => $request], $operation, 'actor-renewed')->assertAccepted()
            ->assertHeader('Edufy-Idempotent-Replay', 'true')->assertExactJson($first->json());
        self::assertSame(1, $admissionLocks, 'Replay entered the fresh admission transaction.');
        $this->scope(function () use ($first, $operation): void {
            self::assertSame(1, AiTask::query()->count());
            $task = AiTask::query()->sole();
            self::assertSame($first->json('data.result.task_id'), $task->id);
            self::assertSame($this->actor, $task->initiated_by);
            self::assertNotSame($operation, $task->operation_id, 'Wire caller IDs have their own internal run namespace.');
            self::assertSame(AiRunExecution::QUEUED, AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->sole()->state);
            self::assertSame(0, AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->count());
        });
        self::assertSame(1, DB::table('ai_run_request_admissions')->count());
        self::assertSame(1, DB::table('ai_wire_commands')->count());
        self::assertStringNotContainsString('actor-v1', DB::table('ai_wire_commands')->sole()->authorization_binding);
    }

    public function test_contended_replay_preserves_the_committed_task_and_receipt(): void
    {
        $operation = (string) Str::uuid7();
        $payload = ['request' => $this->body()];
        $first = $this->wire('runs.request', $payload, $operation)->assertAccepted();
        config()->set('database.connections.run_replay_probe', DB::connection()->getConfig());
        $probe = DB::connection('run_replay_probe');
        $probe->beginTransaction();
        try {
            $probe->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 6051))', [hash('sha256', "ai\0content\0".$operation)]);
            $this->wire('runs.request', $payload, $operation)->assertConflict()
                ->assertJsonPath('code', 'conflict')->assertJsonPath('details.0.reason', 'command_in_progress')->assertHeader('Retry-After', '1');
        } finally {
            $probe->rollBack();
            DB::purge('run_replay_probe');
        }
        $this->wire('runs.request', $payload, $operation)->assertAccepted()
            ->assertHeader('Edufy-Idempotent-Replay', 'true')->assertExactJson($first->json());
        self::assertSame(1, DB::table('ai_wire_commands')->count());
        $this->scope(fn () => self::assertSame(1, AiTask::query()->count()));
    }

    #[DataProvider('callerEstimates')]
    public function test_caller_estimate_cannot_override_catalog_price(?string $estimate): void
    {
        AiAgent::query()->where('code', 'content_script_writer')->update(['credit_price' => '1.2345']);
        $operation = (string) Str::uuid7();
        $body = $this->body();
        if ($estimate !== null) {
            $body['estimate'] = $estimate;
        }
        $reservation = (string) Str::uuid7();
        $reservations = Mockery::mock(CommerceReservations::class);
        $reservations->shouldReceive('reserve')->once()->andReturnUsing(function ($key, $account, $amount) use ($reservation): ReservationAnswer {
            self::assertSame(0, DB::transactionLevel());
            self::assertSame('school:'.$this->school, $account);
            self::assertSame(12345, $amount);

            return ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String());
        });
        app()->instance(CommerceReservations::class, $reservations);
        $first = $this->wire('runs.request', ['request' => $body], $operation)->assertAccepted();
        $this->wire('runs.request', ['request' => $body], $operation)->assertAccepted()
            ->assertHeader('Edufy-Idempotent-Replay', 'true')->assertExactJson($first->json());
        $this->scope(function () use ($reservation): void {
            $task = AiTask::query()->sole();
            self::assertSame('1.2345', $task->estimate);
            self::assertSame('1.2345', $task->credits_cost);
            self::assertSame($reservation, $task->reservation_id);
            $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole();
            self::assertSame(AiRunIntent::RESERVED, $intent->state);
            self::assertSame(12345, $intent->amount_minor);
            self::assertSame($task->id, $intent->task_id);
        });
    }

    #[DataProvider('callerEstimates')]
    public function test_zero_catalog_price_stays_free_regardless_of_caller_estimate(?string $estimate): void
    {
        $body = $this->body();
        if ($estimate !== null) {
            $body['estimate'] = $estimate;
        }
        $reservations = Mockery::mock(CommerceReservations::class);
        $reservations->shouldNotReceive('reserve');
        app()->instance(CommerceReservations::class, $reservations);
        $this->wire('runs.request', ['request' => $body])->assertAccepted();
        $this->scope(function (): void {
            $task = AiTask::query()->sole();
            self::assertSame('0.0000', $task->estimate);
            self::assertSame('0.0000', $task->credits_cost);
            self::assertNull($task->reservation_id);
            self::assertSame(0, AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->count());
        });
    }

    public static function callerEstimates(): array
    {
        return ['zero' => ['0'], 'decimal zero' => ['0.0000'], 'lower' => ['0.0001'], 'higher' => ['2.0000'], 'omitted' => [null]];
    }

    public function test_zero_caller_estimate_does_not_bypass_commerce_rejection(): void
    {
        AiAgent::query()->where('code', 'content_script_writer')->update(['credit_price' => '1.2345']);
        $reservations = Mockery::mock(CommerceReservations::class);
        $reservations->shouldReceive('reserve')->once()->withArgs(fn ($key, $account, $amount) => $amount === 12345)
            ->andReturn(ReservationAnswer::rejected('insufficient_credits'));
        app()->instance(CommerceReservations::class, $reservations);
        $this->wire('runs.request', ['request' => [...$this->body(), 'estimate' => '0']])->assertUnprocessable();
        $this->scope(function (): void {
            self::assertSame(0, AiTask::query()->count());
            self::assertSame(0, AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->count());
            self::assertSame(AiRunIntent::REJECTED, AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole()->state);
        });
    }

    public function test_changed_input_actor_and_scope_cannot_adopt_an_operation(): void
    {
        $operation = (string) Str::uuid7();
        $body = $this->body();
        $this->wire('runs.request', ['request' => $body], $operation)->assertAccepted();
        $changed = [...$body, 'input' => ['prompt' => 'another script']];
        $this->wire('runs.request', ['request' => $changed], $operation)->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
        $this->wire('runs.request', ['request' => [...$body, 'initiated_by' => (string) Str::uuid7()]], $operation)->assertForbidden();
        $this->principal->actor = (string) Str::uuid7();
        InteractiveWorld::world()->enroll($this->school, $this->principal->actor);
        $this->wire('runs.request', ['request' => $body], $operation)->assertForbidden();
        $this->wire('runs.request', ['request' => $body], scope: [
            'type' => 'school', 'owner' => 'ai', 'id' => (string) Str::uuid7(), 'purpose' => 'runs.request',
        ])->assertForbidden();
        self::assertSame(1, DB::table('ai_run_request_admissions')->count());
        $this->scope(fn () => self::assertSame(1, AiTask::query()->count()));
    }

    public function test_current_membership_entitlement_and_consent_are_required_on_admission_and_replay(): void
    {
        $student = (string) Str::uuid7();
        $body = [...$this->body(), 'student_id' => $student];
        $operation = (string) Str::uuid7();
        $world = InteractiveWorld::world();
        $this->wire('runs.request', ['request' => $body], $operation)->assertForbidden();
        $world->consent($this->actor, $student, $this->school, 'personal_data');
        $first = $this->wire('runs.request', ['request' => $body], $operation)->assertAccepted();
        $world->consent($this->actor, $student, $this->school, 'personal_data', false);
        $this->wire('runs.request', ['request' => $body], $operation)->assertForbidden();
        $world->consent($this->actor, $student, $this->school, 'personal_data');
        app(CommerceEntitlements::class)->disable($this->school, $body['agent_code']);
        $this->wire('runs.request', ['request' => $body], $operation)->assertForbidden();
        $memberships = Mockery::mock(SchoolMembershipReader::class);
        $memberships->shouldReceive('inSchool')->andReturn(new SchoolMembershipData(false, false, [], []));
        app()->instance(SchoolMembershipReader::class, $memberships);
        $this->resetController();
        $this->wire('runs.request', ['request' => $this->body()])->assertForbidden();
        $this->scope(fn () => self::assertSame($first->json('data.result.task_id'), AiTask::query()->sole()->id));
        self::assertSame(1, DB::table('ai_wire_commands')->count());
    }

    #[DataProvider('retryCatalogPrices')]
    public function test_unknown_reservation_retains_binding_and_reconciles_the_same_operation_outside_locks(string $price, bool $reconcile): void
    {
        AiAgent::query()->where('code', 'content_script_writer')->update(['credit_price' => '1.2345']);
        $operation = (string) Str::uuid7();
        $body = [...$this->body(), 'estimate' => '0'];
        $reservation = (string) Str::uuid7();
        $keys = [];
        $reservations = Mockery::mock(CommerceReservations::class);
        $reservations->shouldReceive('reserve')->twice()->andReturnUsing(function ($key, $account, $amount) use (&$keys, $reservation): ReservationAnswer {
            self::assertSame(0, DB::transactionLevel());
            self::assertSame('school:'.$this->school, $account);
            self::assertSame(12345, $amount);
            $keys[] = $key;

            return count($keys) === 1 ? ReservationAnswer::unknown('lost_reply')
                : ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String());
        });
        app()->instance(CommerceReservations::class, $reservations);
        $this->wire('runs.request', ['request' => $body], $operation)->assertStatus(503)->assertJsonPath('outcome', 'unknown');
        $this->scope(function (): void {
            self::assertSame(0, AiTask::query()->count());
            self::assertSame(AiRunIntent::UNKNOWN, AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole()->state);
        });
        self::assertSame(0, DB::table('ai_wire_commands')->count());
        AiAgent::query()->where('code', 'content_script_writer')->update(['credit_price' => $price]);
        $this->wire('runs.request', ['request' => [...$body, 'estimate' => '2.0000']], $operation)->assertConflict();
        if ($reconcile) {
            $this->travel(61)->seconds();
            $this->scope(fn () => app(ReconcileRunIntents::class)->execute($this->school));
        }
        $this->wire('runs.request', ['request' => $body], $operation)->assertAccepted();
        self::assertCount(2, $keys);
        self::assertSame($keys[0], $keys[1]);
        $this->scope(function () use ($reservation): void {
            self::assertSame(1, AiTask::query()->count());
            $task = AiTask::query()->sole();
            $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole();
            self::assertSame('1.2345', $task->estimate);
            self::assertSame('1.2345', $task->credits_cost);
            self::assertSame($reservation, $task->reservation_id);
            self::assertSame(AiRunIntent::RESERVED, $intent->state);
            self::assertSame(12345, $intent->amount_minor);
            self::assertSame($task->id, $intent->task_id);
            self::assertSame($task->operation_id, $intent->operation_id);
            self::assertSame($task->request_hash, $intent->data_ref);
            self::assertSame(1, AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->count());
        });
    }

    public static function retryCatalogPrices(): array
    {
        return ['increased' => ['2.3456', false], 'free' => ['0.0000', false],
            'increased after reconciliation' => ['2.3456', true], 'free after reconciliation' => ['0.0000', true]];
    }

    public function test_lost_wire_receipt_recovers_the_committed_task_without_repeating_dispatch(): void
    {
        $operation = (string) Str::uuid7();
        $body = $this->body();
        DB::statement('ALTER TABLE ai_wire_commands ADD CONSTRAINT fixture_reject_request_receipt CHECK (false)');
        $this->wire('runs.request', ['request' => $body], $operation)->assertStatus(503)->assertJsonPath('outcome', 'unknown');
        $this->scope(fn () => self::assertSame(1, AiTask::query()->count()));
        self::assertSame(0, DB::table('ai_wire_commands')->count());
        DB::statement('ALTER TABLE ai_wire_commands DROP CONSTRAINT fixture_reject_request_receipt');
        $this->wire('runs.request', ['request' => $body], $operation)->assertAccepted()->assertJsonPath('data.result.reused', true);
        $this->scope(fn () => self::assertSame(1, AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->count()));
        self::assertSame(1, DB::table('ai_run_request_admissions')->count());
        self::assertSame(1, DB::table('ai_wire_commands')->count());
    }

    public function test_caller_namespaces_are_distinct_and_legacy_array_input_is_accepted(): void
    {
        $operation = (string) Str::uuid7();
        $body = [...$this->body(), 'input' => [], 'subject_type' => null, 'subject_id' => null];
        $first = $this->wire('runs.request', ['request' => $body], $operation)->assertAccepted();
        config(['aicore.wire.credentials.0.caller' => 'school']);
        $this->resetController();
        $second = $this->wire('runs.request', ['request' => $body], $operation)->assertAccepted();
        self::assertNotSame($first->json('data.result.task_id'), $second->json('data.result.task_id'));
        self::assertSame(2, DB::table('ai_run_request_admissions')->count());
    }

    public function test_invalid_input_and_service_bearer_fail_before_admission(): void
    {
        $body = $this->body();
        $this->wire('runs.request', ['request' => $body], bearer: 'wrong')->assertUnauthorized();
        $this->wire('runs.request', ['request' => [...$body, 'agent_code' => 'unknown_agent']])->assertUnprocessable();
        $this->wire('runs.request', ['request' => [...$body, 'student_id' => 'invalid']])->assertUnprocessable();
        $this->wire('runs.request', ['request' => [...$body, 'input' => ['prompt' => str_repeat('x', 66000)]]])->assertUnprocessable();
        $this->wire('runs.request', ['request' => [...$body, 'credit_account_id' => (string) Str::uuid7()]])->assertForbidden();
        self::assertSame(0, DB::table('ai_run_request_admissions')->count());
        $this->scope(fn () => self::assertSame(0, AiTask::query()->count()));
    }

    private function body(): array
    {
        return ['agent_code' => 'content_script_writer', 'school_id' => $this->school, 'input' => ['prompt' => 'script for content U3'],
            'subject_type' => 'cnt_modules', 'subject_id' => (string) Str::uuid7(), 'initiated_by' => $this->actor];
    }

    private function assertAuthorityOutsideTransactions(): void
    {
        $grants = Mockery::mock(EntitlementPort::class);
        $grants->shouldReceive('isAgentEnabled')->twice()->andReturnUsing(function (): bool {
            self::assertSame(0, DB::transactionLevel());

            return true;
        });
        app()->instance(EntitlementPort::class, $grants);
    }

    private function resetController(): void
    {
        app()->forgetInstance(CredentialStore::class);
        app()->forgetInstance(WireKernel::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
    }
}
