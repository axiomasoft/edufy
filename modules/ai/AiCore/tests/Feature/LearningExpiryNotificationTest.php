<?php

declare(strict_types=1);

use AiCore\Application\Lifecycle\LearningExpiryNotification;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Contracts\Lifecycle\LearningExpiryProducerPort;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed Unavailable learning expiry producer adapter by default in AiCoreServiceProvider', function (): void {
    expect(fn () => app(LearningExpiryNotification::class)->processExpiryWindow('op-1', 's1', 1, ['p1']))
        ->toThrow(CapabilityUnavailable::class);
});

it('settles existing PG16 in-flight AiTask reservation on retention expiry, enforces once-only delivery_key idempotency, and reconciles lost reply without duplicate submit', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(LearningExpiryProducerPort::class, $witness);

    $service = app(LearningExpiryNotification::class);
    $schoolId = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();
    $parentId = (string) Str::uuid7();
    $taskId = (string) Str::uuid7();
    $now = CarbonImmutable::now('UTC');

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use (
        $service,
        $witness,
        $schoolId,
        $studentId,
        $parentId,
        $taskId,
        $now,
    ): void {
        app(EnsureTaskPartitions::class)->execute();
        $task = AiTask::factory()->create([
            'school_id' => $schoolId,
            'student_id' => $studentId,
            'reservation_id' => (string) Str::uuid7(),
            'status' => AiTaskStatus::Running->value,
            'confirm_required' => false,
            'estimate' => 0,
            'credits_cost' => 0,
            'started_at' => $now,
        ]);
        $taskId = $task->id;

        // S11: Refuses fabricated pre-task ID that does not exist in ai_tasks!
        expect(fn () => $service->processExpiryWindow(
            operationId: (string) Str::uuid7(),
            studentId: $studentId,
            expiryEpoch: 1,
            recipientIds: [$parentId],
            visibilityRevision: 2,
            inFlightTaskId: (string) Str::uuid7(),
            taskSettlementDecision: 'release',
        ))->toThrow(DomainException::class, 'EXPIRY_CANNOT_SETTLE_MISSING_OR_FOREIGN_PRE_TASK_ID');

        // S11 & S12: Valid in-flight task is settled once and expiry notification intent is emitted once.
        $op1 = (string) Str::uuid7();
        $first = $service->processExpiryWindow(
            operationId: $op1,
            studentId: $studentId,
            expiryEpoch: 1,
            recipientIds: [$parentId],
            visibilityRevision: 2,
            inFlightTaskId: $taskId,
            taskSettlementDecision: 'release',
        );

        expect($first['delivery_key'])->toBe("learning_expiry:{$studentId}:epoch:1")
            ->and($first['notification_state'])->toBe('confirmed')
            ->and($first['replayed_or_reconciled'])->toBeFalse()
            ->and($first['task_settlement']['task_id'])->toBe($taskId)
            ->and($first['task_settlement']['status'])->toBe('released')
            ->and($first['crisis_fork_independent'])->toBeTrue()
            ->and($witness->expiryIntentSubmits)->toBe(1);

        // S13: Retry with a new operationId for the same (studentId, expiryEpoch) reconciles via queryExpiryNotificationStatus without a second submit!
        $second = $service->processExpiryWindow(
            operationId: (string) Str::uuid7(),
            studentId: $studentId,
            expiryEpoch: 1,
            recipientIds: [$parentId],
            visibilityRevision: 2,
            inFlightTaskId: $taskId,
            taskSettlementDecision: 'release',
        );

        expect($second['replayed_or_reconciled'])->toBeTrue()
            ->and($second['intent_id'])->toBe($first['intent_id'])
            ->and($witness->expiryIntentSubmits)->toBe(1);
    });
});
