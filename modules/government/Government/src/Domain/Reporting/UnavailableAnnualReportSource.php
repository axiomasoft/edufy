<?php

declare(strict_types=1);

namespace Government\Domain\Reporting;

use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use LogicException;

/** Missing M4/M5/M6/M8 inputs are unavailable, never synthetic production receipts. */
final class UnavailableAnnualReportSource implements AnnualReportSource
{
    public function manifest(GovProjectionGeneration $generation, JurisdictionAuthorityCut $authority, array $jurisdictions): array
    {
        $this->unavailable();
    }

    public function snapshot(array $manifest, string $schoolId): GovSchoolContingentSnapshot
    {
        $this->unavailable();
    }

    public function reconcile(array $manifest, string $outputDigest, int $count): array
    {
        $this->unavailable();
    }

    public function assertCurrent(array $manifest): void
    {
        $this->unavailable();
    }

    public function release(array $manifest, array $receipt): void
    {
        $this->unavailable();
    }

    private function unavailable(): never
    {
        throw new LogicException('Annual report unavailable: complete source session/coverage/reconciliation and current processing authority/policy are unknown (M4/M5/M6/M8).');
    }
}
