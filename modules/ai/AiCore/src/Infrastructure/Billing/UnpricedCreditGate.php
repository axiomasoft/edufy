<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Billing;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;

/** @deprecated P9.3 — не привязан в контейнере; оставлен для истории, не реализует CreditGate. */
final readonly class UnpricedCreditGate
{
    public function __construct(
        private AuditPort|false|null $audit = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function reserve(?string $accountId, string $estimate): never
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.unpricedcreditgate.reserve');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(
            action: 'billing.credit_gate.unpriced',
            schoolId: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId(),
            objectType: 'credit_account',
            objectId: $accountId,
            payload: [
                'estimate' => $estimate,
                'account_id' => $accountId,
                'result' => 'unpriced',
            ],
        ));

        throw new \LogicException('UnpricedCreditGate is not bound; use Billing CreditGate.');
    }

    public function release(string $reservationId): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.unpricedcreditgate.release');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(
            action: 'billing.credit_gate.release_noop',
            objectType: 'credit_reservation',
            objectId: $reservationId,
            payload: ['reason' => 'unpriced_stub'],
        ));
    }
}
