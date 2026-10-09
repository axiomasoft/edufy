<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Carbon\CarbonImmutable;
use Marketplace\Infrastructure\Market\MktPartnerAgreementStoreRepository;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class AcceptPartnerAgreement
{
    public function __construct(
        private MktPartnerAgreementStoreRepository|false|null $agreements = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $agreementId, string $acceptedBy): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): null => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->agreements, \Marketplace\Infrastructure\Market\MktPartnerAgreementStoreRepository::class)->recordAcceptance(
            agreementId: $agreementId,
            acceptedBy: $acceptedBy,
            acceptedAt: CarbonImmutable::now('UTC'),
        ));
    }
}
