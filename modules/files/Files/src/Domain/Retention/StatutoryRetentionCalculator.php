<?php

declare(strict_types=1);

namespace Files\Domain\Retention;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class StatutoryRetentionCalculator
{
    public function __construct(private int $configuredMinYears = 5) {}

    public function category(string $documentCategory): ?string
    {
        return match ($documentCategory) {
            'invoice', 'act', 'upd', 'credit_note', 'correction' => 'accounting_primary',
            'crm_contract' => null,
            default => throw new InvalidArgumentException('invalid_document_category'),
        };
    }

    public function floor(string $documentCategory, ?int $reportingYear, DateTimeImmutable $now): DateTimeImmutable
    {
        if ($this->category($documentCategory) === null) {
            return $now;
        }
        if ($reportingYear === null || $reportingYear < 2020 || $reportingYear > 2100) {
            throw new InvalidArgumentException('reporting_year_required');
        }

        return new DateTimeImmutable(sprintf('%04d-01-01T00:00:00Z', $reportingYear + max(5, $this->configuredMinYears) + 1));
    }

    public static function timestamp(DateTimeImmutable $date): string
    {
        $utc = $date->setTimezone(new DateTimeZone('UTC'));

        return $utc->format($utc->format('u') === '000000' ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z');
    }
}
