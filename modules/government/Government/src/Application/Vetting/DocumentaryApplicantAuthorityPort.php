<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

/**
 * M1/M3 applicant authentication and authority revalidation boundary (azguard / Identity applicant carrier).
 * Production binds UnavailableDocumentaryApplicantAuthority (fail-closed) until M1/M3 live carrier is configured.
 */
interface DocumentaryApplicantAuthorityPort
{
    public function authenticateApplicant(
        string $credential,
        string $operationId,
        string $purpose,
        VettingClock $clock,
    ): ApplicantActorContext;

    public function revalidateApplicant(
        string $credential,
        ApplicantActorContext $initial,
        string $operationId,
        string $purpose,
        VettingClock $clock,
    ): ApplicantActorContext;
}
