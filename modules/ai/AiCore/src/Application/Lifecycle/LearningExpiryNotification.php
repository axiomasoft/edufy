<?php

declare(strict_types=1);

namespace AiCore\Application\Lifecycle;

use AiCore\Contracts\Lifecycle\LearningExpiryProducerPort;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\WireCommand;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Coordinates retention expiry window, in-flight task reservation settlement, and once-only
 * learning expiry notification production outside SQL locks (I23 LD9; S11–S16).
 */
final readonly class LearningExpiryNotification
{
    public function __construct(
        private LearningExpiryProducerPort $producer,
    ) {}

    /**
     * Race in-flight task settlement against retention expiry and emit at most one expiry notification
     * per (student_id, expiry_epoch), reconciling lost replies via status check before any retry (S11, S12, S13, S16).
     *
     * @param  list<string>  $recipientIds
     * @return array{
     *     delivery_key: string,
     *     student_id: string,
     *     expiry_epoch: int,
     *     intent_id: ?string,
     *     notification_state: string,
     *     replayed_or_reconciled: bool,
     *     task_settlement: ?array{task_id: string, status: string, settlement_ref: string},
     *     crisis_fork_independent: true
     * }
     */
    public function processExpiryWindow(
        string $operationId,
        string $studentId,
        int $expiryEpoch,
        array $recipientIds,
        int $visibilityRevision = 1,
        ?string $inFlightTaskId = null,
        string $taskSettlementDecision = 'release',
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Learning expiry window processing must run outside an open SQL transaction.');
        }

        $deliveryKey = "learning_expiry:{$studentId}:epoch:{$expiryEpoch}";
        $requestHash = hash('sha256', (string) json_encode([
            'student_id' => $studentId,
            'expiry_epoch' => $expiryEpoch,
            'recipient_ids' => array_values($recipientIds),
            'visibility_revision' => $visibilityRevision,
            'in_flight_task_id' => $inFlightTaskId,
            'task_settlement_decision' => $taskSettlementDecision,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $existingCmd = WireCommand::findOutcome('ai.learning_expiry', $operationId);

        if ($existingCmd !== null) {
            if (! hash_equals((string) $existingCmd->input_hash, $requestHash)) {
                throw new LogicException('IDEMPOTENCY_CONFLICT');
            }
            /** @var array<string, mixed> $saved */
            $saved = json_decode((string) $existingCmd->response_body, true, 512, JSON_THROW_ON_ERROR);
            $saved['replayed_or_reconciled'] = true;

            return $saved;
        }

        // S11: Never fabricate pre-task IDs! If an in-flight task ID is supplied, verify it exists in ai_tasks before settling.
        $taskSettlement = null;
        if ($inFlightTaskId !== null) {
            $task = AiTask::query()->find($inFlightTaskId);
            if (! $task instanceof AiTask || $task->student_id !== $studentId) {
                throw new DomainException('EXPIRY_CANNOT_SETTLE_MISSING_OR_FOREIGN_PRE_TASK_ID:'.$inFlightTaskId);
            }
            $settled = $this->producer->settleTaskReservationOnExpiry($inFlightTaskId, $taskSettlementDecision);
            $taskSettlement = [
                'task_id' => $inFlightTaskId,
                'status' => (string) $settled['status'],
                'settlement_ref' => (string) $settled['settlement_ref'],
            ];
        }

        // S13: Reconcile any prior lost reply on this deterministic delivery_key before submitting!
        $priorStatus = $this->producer->queryExpiryNotificationStatus($deliveryKey);
        if (in_array($priorStatus['state'] ?? 'absent', ['pending', 'confirmed'], true)) {
            $response = [
                'delivery_key' => $deliveryKey,
                'student_id' => $studentId,
                'expiry_epoch' => $expiryEpoch,
                'intent_id' => $priorStatus['intent_id'],
                'notification_state' => (string) $priorStatus['state'],
                'replayed_or_reconciled' => true,
                'task_settlement' => $taskSettlement,
                'crisis_fork_independent' => true,
            ];
            $this->recordCommand($operationId, $requestHash, $response);

            return $response;
        }

        // S12: Submit once-only learning expiry notification intent outside SQL locks.
        $submitted = $this->producer->submitExpiryNotificationIntent(
            deliveryKey: $deliveryKey,
            studentId: $studentId,
            expiryEpoch: $expiryEpoch,
            recipientIds: array_values($recipientIds),
            visibilityRevision: $visibilityRevision,
        );

        $response = [
            'delivery_key' => $deliveryKey,
            'student_id' => $studentId,
            'expiry_epoch' => $expiryEpoch,
            'intent_id' => $submitted['intent_id'],
            'notification_state' => (string) $submitted['state'],
            'replayed_or_reconciled' => false,
            'task_settlement' => $taskSettlement,
            'crisis_fork_independent' => true,
        ];

        $this->recordCommand($operationId, $requestHash, $response);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function recordCommand(string $operationId, string $requestHash, array $response): void
    {
        DB::transaction(static function () use ($operationId, $requestHash, $response): void {
            WireCommand::recordOutcome(
                callerService: 'ai.learning_expiry',
                operationId: $operationId,
                inputHash: $requestHash,
                authorizationBinding: 'learning_expiry:'.($response['student_id'] ?? 'unknown'),
                responseBody: $response,
            );
        });
    }
}
