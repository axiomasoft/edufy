<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class PurchaseListing
{
    public function __construct(private StateMachinePort|false|null $machines = null, private TenantContext|false|null $tenant = null) {}

    public function execute(string $listingId, string $buyerId, string $studentId, ?string $externalPaymentId = null): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.purchaselisting.execute');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->create(
            edge: 'course.purchase',
            subjectType: 'mkt_purchase',
            payload: [
                'listing_id' => $listingId,
                'buyer_id' => $buyerId,
                'student_id' => $studentId,
                'external_id' => $externalPaymentId,
            ],
            actorId: $buyerId,
        ));
    }

    /** @param array<string, mixed> $payload */
    public function createAction(array $payload, ?string $actorId): string
    {
        return app(PurchaseListingWriter::class)->createFromPayload(payload: $payload);
    }
}
