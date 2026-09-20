<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\School;

final readonly class ResolvePostpaidInvoicing
{
    public function __construct(
        private SettingsPort $settings,
        private TenantContext $tenant,
    ) {}

    /** @return array{postpaid_invoicing: bool} */
    public function payloadForSchool(string $schoolId): array
    {
        return [
            'postpaid_invoicing' => $this->tenant->runForSchool(
                schoolId: $schoolId,
                operation: fn (): bool => (bool) $this->settings->resolve(
                    key: 'billing.postpaid_invoicing',
                    scopeIds: ['school' => $schoolId],
                ),
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{postpaid_invoicing: bool}
     */
    public function payloadForInvoice(array $snapshot): array
    {
        $schoolId = $this->schoolIdFromCustomer(snapshot: $snapshot);

        return $schoolId === null ? ['postpaid_invoicing' => false] : $this->payloadForSchool(schoolId: $schoolId);
    }

    /** @param array<string, mixed> $snapshot */
    private function schoolIdFromCustomer(array $snapshot): ?string
    {
        $customerType = $snapshot['customer_type'] ?? null;
        $customerId = $snapshot['customer_id'] ?? null;
        if (! is_string($customerType) || ! is_string($customerId)) {
            return null;
        }

        if ($customerType === (new School)->getMorphClass()) {
            return $customerId;
        }

        return null;
    }
}
