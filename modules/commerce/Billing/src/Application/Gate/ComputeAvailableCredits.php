<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Gate\SlotReservationRepository;
use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;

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
            return \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(
                schoolId: $account->holder_id,
                operation: fn (): string => $this->available($account),
            );
        }

        return \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => $this->available($account));
    }

    /** @return numeric-string */
    private function available(CreditAccount $account): string
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.gate.computeavailablecredits.available');
        $buffer = ModelSnapshot::numericFromScalar(\Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'billing.overdraft_buffer_credits'));
        $ttlMinutes = 60 * ModelSnapshot::intFromScalar(\Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'ai.confirmation_reservation_ttl_hours'));
        $reserved = ModelSnapshot::numericFromScalar(
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->slots, \Billing\Infrastructure\Gate\SlotReservationRepository::class)->sumActiveEstimates(accountId: $account->id, ttlMinutes: $ttlMinutes),
        );

        return bcsub(bcadd($account->balance, $buffer, 4), $reserved, 4);
    }
}
