<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use LogicException;

final readonly class UnavailableDocumentaryAttachmentStage implements DocumentaryAttachmentStagePort
{
    public function status(
        string $prepareKey,
        string $actorId,
        string $verificationId,
        string $ministryId,
        array $oldFileIds,
        array $newFileIds,
        int $expectedRevision,
        VettingClock $clock,
    ): array {
        throw $this->unavailable();
    }

    public function prepare(
        string $prepareKey,
        string $actorId,
        string $verificationId,
        string $ministryId,
        array $oldFileIds,
        array $newFileIds,
        int $expectedRevision,
        VettingClock $clock,
    ): PreparedAttachmentInput {
        throw $this->unavailable();
    }

    public function commitBinding(
        string $actorId,
        string $verificationId,
        string $ministryId,
        string $prepareKey,
        int $expectedRevision,
        string $requestHash,
    ): void {
        throw $this->unavailable();
    }

    private function unavailable(): LogicException
    {
        return new LogicException('Documentary attachment staging is unavailable: M2/M3 attachment staging port (vaulter) is not configured in production.');
    }
}
