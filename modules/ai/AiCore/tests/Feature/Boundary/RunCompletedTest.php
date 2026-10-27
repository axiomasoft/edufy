<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use AiCore\Application\Run\AiTaskRunWriter;
use AiCore\Application\Run\CompleteAgentRun;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\AiWireFixture;
use AiCore\Tests\Support\CommittedRunDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;

final class RunCompletedTest extends ServiceTestCase
{
    use AiWireFixture, CommittedRunDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWire();
    }

    public function test_auto_completion_emits_one_typed_event_and_retains_the_legacy_event(): void
    {
        $task = $this->task(['status' => AiTaskStatus::Running, 'confirm_required' => false]);
        $this->scope(function () use ($task): void {
            app(CompleteAgentRun::class)->execute($task->id);
            self::assertSame(AiTaskStatus::Completed, $task->refresh()->status);
            self::assertSame(1, DB::table('carrier_outbox')->where('name', 'aicore.task.completed')->count());
            $event = DB::table('carrier_outbox')->where('name', 'aicore.run.completed')->sole();
            $payload = json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertEquals(['task_id' => $task->id, 'agent_code' => $task->agent_code, 'status' => 'completed',
                'subject_type' => $task->subject_type, 'subject_id' => $task->subject_id, 'school_id' => $this->school], $payload);
            $schema = 'https://contracts.edufy.internal/ai/events/aicore.run.completed/v1.schema.json';
            $envelope = ['event_id' => $event->id, 'name' => $event->name, 'version' => 1, 'producer' => 'ai',
                'occurred_at' => now()->toIso8601String(), 'correlation_id' => null, 'causation_id' => null,
                'scope' => ['type' => 'school', 'owner' => 'ai', 'id' => $this->school, 'purpose' => 'run.completed'],
                'aggregate_id' => null, 'revision' => null, 'payload' => $payload];
            self::assertSame([], app(ContractCatalog::class)->validator()->validate(json_decode(json_encode($envelope)), $schema));
            try {
                app(CompleteAgentRun::class)->execute($task->id);
                self::fail('A terminal task completed twice.');
            } catch (\Throwable $error) {
                self::assertNotInstanceOf(AssertionFailedError::class, $error);
            }
            self::assertSame(1, DB::table('carrier_outbox')->where('name', 'aicore.run.completed')->count());
        });
    }

    public function test_known_failure_and_timeout_actions_emit_the_failed_status_with_nullable_subject(): void
    {
        foreach (['task.fail', 'task.timeout'] as $edge) {
            $task = $this->task(['status' => AiTaskStatus::Running, 'subject_type' => null, 'subject_id' => null]);
            $this->scope(function () use ($task, $edge): void {
                DB::transaction(fn () => app(AiTaskRunWriter::class)->transitionAction($edge, $task->toArray(), ['error' => $edge === 'task.timeout' ? 'timeout' : 'provider_refused']));
                $rows = DB::table('carrier_outbox')->where('name', 'aicore.run.completed')->get();
                $payloads = $rows->map(fn ($row) => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR));
                $payload = $payloads->firstWhere('task_id', $task->id);
                self::assertSame('failed', $payload['status']);
                self::assertNull($payload['subject_type']);
                self::assertNull($payload['subject_id']);
            });
        }
    }

    public function test_outbox_failure_rolls_back_the_terminal_transition_and_legacy_outbox(): void
    {
        $task = $this->task(['status' => AiTaskStatus::AwaitingConfirmation]);
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT fixture_reject_run_completed CHECK (name <> 'aicore.run.completed')");
        $this->decide($task)->assertStatus(503)->assertJsonPath('outcome', 'unknown');
        $this->scope(function () use ($task): void {
            self::assertSame(AiTaskStatus::AwaitingConfirmation, $task->refresh()->status);
            self::assertSame(0, DB::table('carrier_outbox')->count());
            self::assertSame(0, DB::table('ai_wire_commands')->count());
        });
    }

    public function test_platform_task_keeps_null_school_in_the_terminal_event(): void
    {
        $task = app(TenantContext::class)->runFor(TenantKey::platform(), function () {
            $agent = AiAgent::query()->where('code', 'homework_check')->sole();

            return AiTask::factory()->create([
                'agent_id' => $agent->id, 'school_id' => null, 'status' => AiTaskStatus::Running, 'confirm_required' => false,
            ]);
        });
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($task): void {
            app(CompleteAgentRun::class)->execute($task->id);
            $row = DB::table('carrier_outbox')->where('name', 'aicore.run.completed')->sole();
            self::assertNull(json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['school_id']);
        });
    }
}
