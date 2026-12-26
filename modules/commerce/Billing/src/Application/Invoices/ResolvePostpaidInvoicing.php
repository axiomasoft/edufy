<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Domain\LegacyMorphTypes;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ResolvePostpaidInvoicing
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /** @return array{postpaid_invoicing: bool} */
    public function payloadForSchool(string $schoolId): array
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.invoices.resolvepostpaidinvoicing.payloadForSchool', 'commerce');

        return [
            'postpaid_invoicing' => RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), fn (): bool => (bool) RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(
                key: 'billing.postpaid_invoicing',
                scopeIds: ['school' => $schoolId],
            )),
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
        RuntimeOwnerAdmission::requireFor('commerce.application.invoices.resolvepostpaidinvoicing.schoolIdFromCustomer', 'commerce');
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
