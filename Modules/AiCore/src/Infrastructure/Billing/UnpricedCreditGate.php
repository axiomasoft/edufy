<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Billing;

use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\TenantContext;

/** @deprecated P9.3 — не привязан в контейнере; оставлен для истории, не реализует CreditGate. */
final readonly class UnpricedCreditGate
{
    public function __construct(
        private AuditPort $audit,
        private TenantContext $tenant,
    ) {}

    public function reserve(?string $accountId, string $estimate): never
    {
        $this->audit->write(new AuditRecord(
            action: 'billing.credit_gate.unpriced',
            schoolId: $this->tenant->schoolId(),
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
        $this->audit->write(new AuditRecord(
            action: 'billing.credit_gate.release_noop',
            objectType: 'credit_reservation',
            objectId: $reservationId,
            payload: ['reason' => 'unpriced_stub'],
        ));
    }
}
