<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Gate\SlotReservationRepository;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ComputeAvailableCredits
{
    public function __construct(
        private SlotReservationRepository|false|null $slots = null,
        private SettingsPort|false|null $settings = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /** @return numeric-string */
    public function execute(CreditAccount $account): string
    {
        if (in_array($account->holder_type, ['org_schools', LegacyMorphTypes::SCHOOL], true)) {
            return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $account->holder_id), fn (): string => $this->available($account));
        }

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => $this->available($account));
    }

    /** @return numeric-string */
    private function available(CreditAccount $account): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.gate.computeavailablecredits.available', 'commerce');
        $buffer = ModelSnapshot::numericFromScalar(RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'billing.overdraft_buffer_credits'));
        $ttlMinutes = 60 * ModelSnapshot::intFromScalar(RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'ai.confirmation_reservation_ttl_hours'));
        $reserved = ModelSnapshot::numericFromScalar(
            RuntimeOwnerAdmission::resolveCollaborator($this->slots, SlotReservationRepository::class)->sumActiveEstimates(accountId: $account->id, ttlMinutes: $ttlMinutes),
        );

        return bcsub(bcadd($account->balance, $buffer, 4), $reserved, 4);
    }
}
