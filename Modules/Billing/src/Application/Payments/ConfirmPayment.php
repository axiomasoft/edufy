<?php

declare(strict_types=1);

namespace Billing\Application\Payments;

use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class ConfirmPayment
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $paymentId, bool $succeeded, ?string $actorId = null): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.payments.confirmpayment.execute');
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(
            fn () => \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Platform\Contracts\StateMachinePort::class)->fire(
                edge: $succeeded ? 'payment.succeed' : 'payment.fail',
                subjectType: 'payment',
                subjectId: $paymentId,
                actorId: $actorId,
            ),
        );
    }
}
