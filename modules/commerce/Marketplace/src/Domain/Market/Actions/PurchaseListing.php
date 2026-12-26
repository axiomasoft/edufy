<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use LogicException;
use Marketplace\Contracts\Purchase\PurchaseAdmissionPort;
use Marketplace\Contracts\Purchase\PurchaseAdmissionRequest;
use Marketplace\Domain\Market\Services\PurchaseGuard;

final readonly class PurchaseListing
{
    public function __construct(private StateMachinePort|false|null $machines = null, private TenantContext|false|null $tenant = null, private ?PurchaseAdmissionPort $admission = null) {}

    public function execute(string $listingId, string $buyerId, string $studentId, ?string $externalPaymentId = null): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.purchaselisting.execute', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => app(PurchaseGuard::class)->createAdmitted(
            $this->admission ?? app(PurchaseAdmissionPort::class),
            new PurchaseAdmissionRequest('listing', $listingId, $buyerId, $studentId),
            fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->create(
                edge: 'course.purchase',
                subjectType: 'mkt_purchase',
                payload: [
                    'listing_id' => $listingId,
                    'buyer_id' => $buyerId,
                    'student_id' => $studentId,
                    'external_id' => $externalPaymentId,
                ],
                actorId: $buyerId,
            ),
        ));
    }

    /** @param array<string, mixed> $payload */
    public function createAction(array $payload, ?string $actorId): string
    {
        if ($actorId !== ($payload['buyer_id'] ?? null) || ! app(PurchaseGuard::class)->forCreate($payload)) {
            throw new LogicException('Guard отклонил создание.');
        }

        return app(PurchaseListingWriter::class)->createFromPayload(payload: $payload);
    }
}
