<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\LegacyMorphTypes;
use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ResolvePostpaidInvoicing
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /** @return array{postpaid_invoicing: bool} */
    public function payloadForSchool(string $schoolId): array
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.invoices.resolvepostpaidinvoicing.payloadForSchool');
        return [
            'postpaid_invoicing' => \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(
                schoolId: $schoolId,
                operation: fn (): bool => (bool) \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(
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
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.invoices.resolvepostpaidinvoicing.schoolIdFromCustomer');
        $customerType = $snapshot['customer_type'] ?? null;
        $customerId = $snapshot['customer_id'] ?? null;
        if (! is_string($customerType) || ! is_string($customerId)) {
            return null;
        }

        if ($customerType === LegacyMorphTypes::SCHOOL) {
            return $customerId;
        }

        return null;
    }
}
