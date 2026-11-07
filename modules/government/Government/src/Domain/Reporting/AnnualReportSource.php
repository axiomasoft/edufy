<?php

declare(strict_types=1);

namespace Government\Domain\Reporting;

use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovSchoolContingentSnapshot;

/** Internal qualified-source boundary, NOT a wire operation or a grant. All calls run outside SQL transactions.
 * An eventual adapter must enforce current processing authority/policy before reading or retaining aggregates.
 * Local capture markers and v1 facts cannot implement this contract. Production deliberately has no adapter.
 */
interface AnnualReportSource
{
    /** Same generation/key must return the same sealed session, including after a lost reply. */
    public function manifest(GovProjectionGeneration $generation, JurisdictionAuthorityCut $authority, array $jurisdictions): array;

    /** An immutable annual bundle at the manifest's cut, including academic year, contingent, report and GIA proof. */
    public function snapshot(array $manifest, string $schoolId): GovSchoolContingentSnapshot;

    /** Producer-bound receipt for the exact complete staged output/scope; retries use the same session/key. */
    public function reconcile(array $manifest, string $outputDigest, int $count): array;

    /** Current admission, pin, receipt/witness and stricter policy status; unknown/unavailable must throw. */
    public function assertCurrent(array $manifest): void;

    /** Idempotent release after durable publication; a lost reply retains the release obligation. */
    public function release(array $manifest, array $receipt): void;
}
