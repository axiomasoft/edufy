<?php

declare(strict_types=1);

namespace Billing\Application\Payments;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class RefundPayment
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $paymentId, ?string $actorId = null): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.payments.refundpayment.execute');
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(
            fn () => \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                edge: 'payment.refund',
                subjectType: 'payment',
                subjectId: $paymentId,
                actorId: $actorId,
            ),
        );
    }
}
