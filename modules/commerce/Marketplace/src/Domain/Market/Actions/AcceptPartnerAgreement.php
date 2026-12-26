<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Infrastructure\Market\MktPartnerAgreementStoreRepository;

final readonly class AcceptPartnerAgreement
{
    public function __construct(
        private MktPartnerAgreementStoreRepository|false|null $agreements = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $agreementId, string $acceptedBy): void
    {
        RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): null => RuntimeOwnerAdmission::resolveCollaborator($this->agreements, MktPartnerAgreementStoreRepository::class)->recordAcceptance(
            agreementId: $agreementId,
            acceptedBy: $acceptedBy,
            acceptedAt: CarbonImmutable::now('UTC'),
        ));
    }
}
