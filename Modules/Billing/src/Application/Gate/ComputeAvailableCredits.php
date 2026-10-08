<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Gate\SlotReservationRepository;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ComputeAvailableCredits
{
    public function __construct(
        private SlotReservationRepository $slots,
        private SettingsPort $settings,
        private TenantContext $tenant,
    ) {}

    /** @return numeric-string */
    public function execute(CreditAccount $account): string
    {
        if (in_array($account->holder_type, ['org_schools', 'SchoolOrg\\Domain\\Models\\School'], true)) {
            return $this->tenant->runForSchool(
                schoolId: $account->holder_id,
                operation: fn (): string => $this->available($account),
            );
        }

        return $this->tenant->runPlatform(fn (): string => $this->available($account));
    }

    /** @return numeric-string */
    private function available(CreditAccount $account): string
    {
        $buffer = ModelSnapshot::numericFromScalar($this->settings->resolve(key: 'billing.overdraft_buffer_credits'));
        $ttlMinutes = 60 * ModelSnapshot::intFromScalar($this->settings->resolve(key: 'ai.confirmation_reservation_ttl_hours'));
        $reserved = ModelSnapshot::numericFromScalar(
            $this->slots->sumActiveEstimates(accountId: $account->id, ttlMinutes: $ttlMinutes),
        );

        return bcsub(bcadd($account->balance, $buffer, 4), $reserved, 4);
    }
}
