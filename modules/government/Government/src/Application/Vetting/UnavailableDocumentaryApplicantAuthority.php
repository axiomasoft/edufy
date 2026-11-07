<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use LogicException;

final readonly class UnavailableDocumentaryApplicantAuthority implements DocumentaryApplicantAuthorityPort
{
    public function authenticateApplicant(
        string $credential,
        string $operationId,
        string $purpose,
        VettingClock $clock,
    ): ApplicantActorContext {
        throw $this->unavailable();
    }

    public function revalidateApplicant(
        string $credential,
        ApplicantActorContext $initial,
        string $operationId,
        string $purpose,
        VettingClock $clock,
    ): ApplicantActorContext {
        throw $this->unavailable();
    }

    private function unavailable(): LogicException
    {
        return new LogicException('Documentary applicant admission is unavailable: M1/M2/M3 applicant authority carrier (azguard/Identity) is not configured in production.');
    }
}
