<?php

declare(strict_types=1);

namespace Billing\Domain\Tax;

use DateTimeImmutable;
use InvalidArgumentException;

final class StatutoryRetentionCalculator
{
    public function category(string $documentType): string
    {
        return match ($documentType) {
            'invoice', 'act', 'upd', 'credit_note', 'correction' => 'accounting_primary',
            default => throw new InvalidArgumentException('Unsupported primary document type'),
        };
    }

    public function until(
        string $documentType,
        int $reportingYear,
        int $configuredYears,
        ?DateTimeImmutable $archivePolicyUntil = null,
        ?DateTimeImmutable $explicitLegalHoldUntil = null,
        ?DateTimeImmutable $retentionPinnedUntil = null,
    ): DateTimeImmutable {
        $this->category($documentType);
        if ($reportingYear < 2020 || $reportingYear > 2100 || $configuredYears > 9999 - $reportingYear - 1) {
            throw new InvalidArgumentException('Invalid reporting year or retention period');
        }
        $minimum = new DateTimeImmutable(sprintf('%04d-01-01T00:00:00Z', $reportingYear + max(5, $configuredYears) + 1));

        return max($minimum, $archivePolicyUntil, $explicitLegalHoldUntil, $retentionPinnedUntil);
    }
}
