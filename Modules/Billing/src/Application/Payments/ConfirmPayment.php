<?php

declare(strict_types=1);

namespace Billing\Application\Payments;

use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class ConfirmPayment
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
    ) {}

    public function execute(string $paymentId, bool $succeeded, ?string $actorId = null): void
    {
        $this->tenant->runPlatform(
            fn () => $this->machines->fire(
                edge: $succeeded ? 'payment.succeed' : 'payment.fail',
                subjectType: 'payment',
                subjectId: $paymentId,
                actorId: $actorId,
            ),
        );
    }
}
