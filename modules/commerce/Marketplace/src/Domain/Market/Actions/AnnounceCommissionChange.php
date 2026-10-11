<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Marketplace\Infrastructure\Composition\OwnerAdmission;
use Marketplace\Infrastructure\Market\MktCommissionScheduleStoreRepository;

final readonly class AnnounceCommissionChange
{
    public function __construct(
        private MktCommissionScheduleStoreRepository|false|null $schedule = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $commissionRate, CarbonImmutable $announcedAt, CarbonImmutable $effectiveAt): string
    {
        return OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => OwnerAdmission::resolve($this->schedule, MktCommissionScheduleStoreRepository::class)->insert(
            commissionRate: $commissionRate,
            announcedAt: $announcedAt,
            effectiveAt: $effectiveAt,
        ));
    }
}
