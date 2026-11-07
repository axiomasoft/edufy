<?php

declare(strict_types=1);

namespace AiCore\Application\Actions;

use AiCore\Contracts\Actions\ConfirmedActionEffectPort;
use AiCore\Contracts\Actions\ConfirmedActionEffectReceipt;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * P10 (I34): Orchestrates exact confirmed native Action -> owner effect with status, reconcile,
 * replay, revoke, and lost-commit recovery while enforcing H07 (no official grade inferred from single action approval).
 */
final readonly class ConfirmedActionEffectOrchestrator
{
    private const ALLOWED_CONTOURS = [
        'journal.homework',
        'school.process',
        'parent.process',
    ];

    public function __construct(
        private ConfirmedActionEffectPort $effectPort,
        private ?TenantContext $tenant = null,
    ) {}

    /**
     * @param  array<string, mixed>  $confirmedPayload
     */
    public function dispatchConfirmedEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
        string $actorId,
        string $proposalDigest,
        array $confirmedPayload,
        bool $verifyDurableTask = true,
    ): ConfirmedActionEffectReceipt {
        $this->assertNoEnclosingTransaction();
        $this->assertTenantScope($schoolId);

        if ($actionId === '' || $taskId === '' || $operationId === '' || $targetObjectId === '' || $actorId === '' || $proposalDigest === '') {
            throw new DomainException('CONFIRMED_ACTION_ENVELOPE_INCOMPLETE');
        }
        if (! in_array($ownerContour, self::ALLOWED_CONTOURS, true)) {
            throw new DomainException('CONFIRMED_ACTION_UNSUPPORTED_OWNER_CONTOUR');
        }

        // H07 invariant: single action approval MUST NOT infer or auto-write an official grade
        if (($confirmedPayload['infer_official_grade'] ?? false) === true
            || ($confirmedPayload['auto_record_official_mark'] ?? false) === true) {
            throw new DomainException('H07_SINGLE_ACTION_APPROVAL_CANNOT_INFER_OFFICIAL_GRADE');
        }

        $outputBefore = null;
        if ($verifyDurableTask) {
            $task = AiTask::query()->whereKey($taskId)->first();
            if ($task === null || (string) $task->school_id !== $schoolId) {
                throw new DomainException('CONFIRMED_ACTION_TASK_NOT_FOUND_IN_SCHOOL');
            }
            if ($task->status !== AiTaskStatus::Completed) {
                throw new DomainException('CONFIRMED_ACTION_REQUIRES_ATTESTED_COMPLETED_TASK');
            }
            $outputBefore = $task->output;
        }

        $receipt = $this->effectPort->applyConfirmedActionEffect(
            schoolId: $schoolId,
            actionId: $actionId,
            taskId: $taskId,
            operationId: $operationId,
            ownerContour: $ownerContour,
            targetObjectId: $targetObjectId,
            actorId: $actorId,
            proposalDigest: $proposalDigest,
            confirmedPayload: $confirmedPayload,
        );

        if ($receipt->officialGradeInferred) {
            throw new DomainException('H07_DOWNSTREAM_RECEIPT_VIOLATED_GRADE_SEPARATION');
        }

        if ($verifyDurableTask) {
            $taskAfter = AiTask::query()->whereKey($taskId)->first();
            if ($taskAfter !== null && $taskAfter->output !== $outputBefore) {
                throw new DomainException('CONFIRMED_ACTION_MUTATED_AI_TASK_OUTPUT');
            }
        }

        return $receipt;
    }

    public function reconcileEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
    ): ConfirmedActionEffectReceipt {
        $this->assertNoEnclosingTransaction();
        $this->assertTenantScope($schoolId);

        if (! in_array($ownerContour, self::ALLOWED_CONTOURS, true)) {
            throw new DomainException('CONFIRMED_ACTION_UNSUPPORTED_OWNER_CONTOUR');
        }

        return $this->effectPort->reconcileConfirmedActionEffect(
            schoolId: $schoolId,
            actionId: $actionId,
            taskId: $taskId,
            operationId: $operationId,
            ownerContour: $ownerContour,
            targetObjectId: $targetObjectId,
        );
    }

    public function revokeEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
        string $actorId,
        string $reason,
        bool $verifyDurableTask = true,
    ): ConfirmedActionEffectReceipt {
        $this->assertNoEnclosingTransaction();
        $this->assertTenantScope($schoolId);

        if (trim($reason) === '') {
            throw new DomainException('CONFIRMED_ACTION_REVOKE_REASON_REQUIRED');
        }

        $outputBefore = null;
        if ($verifyDurableTask) {
            $task = AiTask::query()->whereKey($taskId)->first();
            if ($task === null || (string) $task->school_id !== $schoolId) {
                throw new DomainException('CONFIRMED_ACTION_TASK_NOT_FOUND_IN_SCHOOL');
            }
            $outputBefore = $task->output;
        }

        $receipt = $this->effectPort->revokeConfirmedActionEffect(
            schoolId: $schoolId,
            actionId: $actionId,
            taskId: $taskId,
            operationId: $operationId,
            ownerContour: $ownerContour,
            targetObjectId: $targetObjectId,
            actorId: $actorId,
            reason: $reason,
        );

        if ($verifyDurableTask) {
            $taskAfter = AiTask::query()->whereKey($taskId)->first();
            if ($taskAfter !== null && $taskAfter->output !== $outputBefore) {
                throw new DomainException('CONFIRMED_ACTION_REVOKE_MUTATED_AI_TASK_OUTPUT');
            }
        }

        return $receipt;
    }

    private function assertNoEnclosingTransaction(): void
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('CONFIRMED_ACTION_EFFECT_REQUIRES_NO_ENCLOSING_TRANSACTION');
        }
    }

    private function assertTenantScope(string $schoolId): void
    {
        $stored = $this->tenant?->key()->storedId();
        if ($stored !== null && $stored !== $schoolId) {
            throw new DomainException('CONFIRMED_ACTION_SCHOOL_SCOPE_MISMATCH');
        }
    }
}
