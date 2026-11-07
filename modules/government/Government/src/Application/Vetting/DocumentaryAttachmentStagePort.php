<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

/**
 * M2/M3 two-phase documentary attachment staging port (vaulter / Files attachment prepare/status/commit).
 * Production binds UnavailableDocumentaryAttachmentStage (fail-closed) until M2/M3 live staging is configured.
 */
interface DocumentaryAttachmentStagePort
{
    /**
     * @param  list<string>  $oldFileIds
     * @param  list<string>  $newFileIds
     * @return array{
     *     status: 'absent'|'in_progress'|'prepared'|'consumed'|'expired',
     *     attachment: ?PreparedAttachmentInput
     * }
     */
    public function status(
        string $prepareKey,
        string $actorId,
        string $verificationId,
        string $ministryId,
        array $oldFileIds,
        array $newFileIds,
        int $expectedRevision,
        VettingClock $clock,
    ): array;

    /**
     * @param  list<string>  $oldFileIds
     * @param  list<string>  $newFileIds
     */
    public function prepare(
        string $prepareKey,
        string $actorId,
        string $verificationId,
        string $ministryId,
        array $oldFileIds,
        array $newFileIds,
        int $expectedRevision,
        VettingClock $clock,
    ): PreparedAttachmentInput;

    public function commitBinding(
        string $actorId,
        string $verificationId,
        string $ministryId,
        string $prepareKey,
        int $expectedRevision,
        string $requestHash,
    ): void;
}
