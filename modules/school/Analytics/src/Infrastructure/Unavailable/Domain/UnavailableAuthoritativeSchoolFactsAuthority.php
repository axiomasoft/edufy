<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable\Domain;

use Analytics\Contracts\AuthoritativeSchoolFactsAuthority;
use LogicException;
use SchoolOrg\Contracts\ReportingCaptureCut;

final readonly class UnavailableAuthoritativeSchoolFactsAuthority implements AuthoritativeSchoolFactsAuthority
{
    public function assertConsumerAuthorized(string $consumer, string $scope, array $selection): void
    {
        throw $this->unavailable();
    }

    public function openingBaselineDate(string $schoolId, string $dataset): ?string
    {
        throw $this->unavailable();
    }

    public function periodClosure(string $schoolId, string $dataset, string $from, string $to, ReportingCaptureCut $cut): array
    {
        throw $this->unavailable();
    }

    public function registrationHash(): string
    {
        throw $this->unavailable();
    }

    public function isSynthetic(): bool
    {
        return false;
    }

    private function unavailable(): LogicException
    {
        return new LogicException('Authoritative school facts source session is unavailable: M4/M5/M6/M8 historical baseline, period closure, and processing policy contracts are not configured.');
    }
}
