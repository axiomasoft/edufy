<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Carbon\CarbonImmutable;
use Marketplace\Infrastructure\Market\MktCommissionScheduleStoreRepository;
use Platform\Contracts\TenantContext;

final readonly class AnnounceCommissionChange
{
    public function __construct(
        private MktCommissionScheduleStoreRepository $schedule,
        private TenantContext $tenant,
    ) {}

    public function execute(string $commissionRate, CarbonImmutable $announcedAt, CarbonImmutable $effectiveAt): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->schedule->insert(
            commissionRate: $commissionRate,
            announcedAt: $announcedAt,
            effectiveAt: $effectiveAt,
        ));
    }
}
