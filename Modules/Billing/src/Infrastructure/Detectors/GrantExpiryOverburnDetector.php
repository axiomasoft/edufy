<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Application\Grants\ComputeGrantRemainder;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Models\CreditEntry;

final readonly class GrantExpiryOverburnDetector
{
    public function __construct(private ComputeGrantRemainder|false|null $remainder = null) {}

    /** @return list<string> */
    public function entryIds(): array
    {
        $violations = [];

        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.detectors.grantexpiryoverburndetector.entryIds');
        CreditEntry::query()
            ->where('entry_type', CreditEntryType::Expiry->value)
            ->whereNotNull('period_key')
            ->orderBy('id')
            ->chunkById(100, function ($entries) use (&$violations): void {
                foreach ($entries as $entry) {
                    $periodKey = (string) $entry->period_key;
                    $remainder = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->remainder, \Billing\Application\Grants\ComputeGrantRemainder::class)->execute(
                        accountId: (string) $entry->account_id,
                        periodKey: $periodKey,
                    );
                    $expired = ltrim((string) $entry->delta, '-');

                    if (bccomp($expired, $remainder, 4) > 0) {
                        $violations[] = (string) $entry->id;
                    }
                }
            });

        return $violations;
    }
}
