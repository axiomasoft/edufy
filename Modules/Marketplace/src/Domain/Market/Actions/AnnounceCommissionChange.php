<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Carbon\CarbonImmutable;
use Marketplace\Infrastructure\Market\MktCommissionScheduleStoreRepository;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class AnnounceCommissionChange
{
    public function __construct(
        private MktCommissionScheduleStoreRepository|false|null $schedule = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $commissionRate, CarbonImmutable $announcedAt, CarbonImmutable $effectiveAt): string
    {
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->schedule, \Marketplace\Infrastructure\Market\MktCommissionScheduleStoreRepository::class)->insert(
            commissionRate: $commissionRate,
            announcedAt: $announcedAt,
            effectiveAt: $effectiveAt,
        ));
    }
}
