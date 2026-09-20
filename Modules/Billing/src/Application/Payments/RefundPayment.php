<?php

declare(strict_types=1);

namespace Billing\Application\Payments;

use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class RefundPayment
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
    ) {}

    public function execute(string $paymentId, ?string $actorId = null): void
    {
        $this->tenant->runPlatform(
            fn () => $this->machines->fire(
                edge: 'payment.refund',
                subjectType: 'payment',
                subjectId: $paymentId,
                actorId: $actorId,
            ),
        );
    }
}
