<?php

declare(strict_types=1);

namespace Billing\Application\Payments;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

final readonly class ConfirmPayment
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $paymentId, bool $succeeded, ?string $actorId = null): void
    {
        OwnerAdmission::require('commerce.application.payments.confirmpayment.execute');
        OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(),
            fn () => OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
                edge: $succeeded ? 'payment.succeed' : 'payment.fail',
                subjectType: 'payment',
                subjectId: $paymentId,
                actorId: $actorId,
            ),
        );
    }
}
