<?php

declare(strict_types=1);

namespace Government\Domain\Reporting;

/**
 * Frozen OO-1 form revision requisites (D160) — written at snapshot build time.
 */
final readonly class ContingentFormRevision
{
    public const CURRENT_REGULATION = '483/2025-09-16';

    public const LEGACY_REGULATION = '358/2024-08-12';

    public const OKUD = '0609562';

    public const PAYLOAD_SCHEMA_VERSION = 'oo1-483-v1';

    public function __construct(
        public string $formRegulationRef,
        public string $formOkud,
        public string $reportingYearLabel,
    ) {}

    public static function currentForAcademicYear(string $yearName): self
    {
        return new self(
            formRegulationRef: self::CURRENT_REGULATION,
            formOkud: self::OKUD,
            reportingYearLabel: self::normalizeReportingYearLabel(yearName: $yearName),
        );
    }

    public static function normalizeReportingYearLabel(string $yearName): string
    {
        if (preg_match('/^(\d{4})\/(\d{4})$/', $yearName, $matches) === 1) {
            return $matches[1].'/'.$matches[2];
        }

        if (preg_match('/^(\d{4})-(\d{4})$/', $yearName, $matches) === 1) {
            return $matches[1].'/'.$matches[2];
        }

        if (preg_match('/^(\d{4})$/', $yearName, $matches) === 1) {
            $start = (int) $matches[1];

            return $start.'/'.($start + 1);
        }

        throw new \InvalidArgumentException('Academic year label must yield a reporting year pair.');
    }
}
