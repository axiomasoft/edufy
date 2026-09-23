<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Carbon\CarbonImmutable;
use Marketplace\Infrastructure\Market\MktPartnerAgreementStoreRepository;
use Platform\Contracts\TenantContext;

final readonly class AcceptPartnerAgreement
{
    public function __construct(
        private MktPartnerAgreementStoreRepository $agreements,
        private TenantContext $tenant,
    ) {}

    public function execute(string $agreementId, string $acceptedBy): void
    {
        $this->tenant->runPlatform(fn (): null => $this->agreements->recordAcceptance(
            agreementId: $agreementId,
            acceptedBy: $acceptedBy,
            acceptedAt: CarbonImmutable::now('UTC'),
        ));
    }
}
