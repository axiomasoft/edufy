<?php

declare(strict_types=1);

namespace Billing\Application\Payments;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

final readonly class RefundPayment
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $paymentId, ?string $actorId = null): void
    {
        OwnerAdmission::require('commerce.application.payments.refundpayment.execute');
        OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(),
            fn () => OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
                edge: 'payment.refund',
                subjectType: 'payment',
                subjectId: $paymentId,
                actorId: $actorId,
            ),
        );
    }
}
