<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Carbon\CarbonImmutable;
use Marketplace\Domain\Market\Models\MktCommissionScheduleEntry;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

final readonly class MktCommissionScheduleStoreRepository
{
    public function insert(string $commissionRate, CarbonImmutable $announcedAt, CarbonImmutable $effectiveAt): string
    {
        OwnerAdmission::require('commerce.infrastructure.market.mktcommissionschedulestorerepository.insert');
        $entry = MktCommissionScheduleEntry::query()->create([
            'commission_rate' => $commissionRate,
            'announced_at' => $announcedAt,
            'effective_at' => $effectiveAt,
        ]);

        $id = $entry->getKey();
        if (! is_string($id)) {
            throw new \LogicException('Commission schedule identifier must be a UUID string.');
        }

        return $id;
    }
}
