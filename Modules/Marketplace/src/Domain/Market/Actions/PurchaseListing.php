<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class PurchaseListing
{
    public function __construct(private StateMachinePort $machines, private TenantContext $tenant) {}

    public function execute(string $listingId, string $buyerId, string $studentId, ?string $externalPaymentId = null): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->create(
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
