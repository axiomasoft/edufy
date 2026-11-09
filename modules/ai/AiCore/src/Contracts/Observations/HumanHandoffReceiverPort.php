<?php

declare(strict_types=1);

namespace AiCore\Contracts\Observations;

/**
 * OH6: External notifications ordinary educational human handoff receiver port.
 */
interface HumanHandoffReceiverPort
{
    /**
     * @param  array<string, mixed>  $summary
     * @return array{
     *     outcome: 'receiver_persisted'|'human_acknowledged'|'delivery_unknown'|'rejected',
     *     receipt_id: ?string,
     *     reason: ?string
     * }
     */
    public function submitHandoff(
        string $handoffKey,
        string $sessionId,
        string $contextKind,
        ?string $schoolId,
        string $recipientId,
        string $purpose,
        array $summary,
        string $confirmationDigest,
    ): array;

    /**
     * @return array{
     *     state: 'absent'|'receiver_persisted'|'human_acknowledged'|'withdrawn'|'rejected',
     *     receipt_id: ?string
     * }
     */
    public function queryHandoffStatus(string $handoffKey): array;

    /**
     * @return array{withdrawn: bool, receipt_id: ?string}
     */
    public function withdrawHandoff(string $handoffKey, string $reason): array;
}
