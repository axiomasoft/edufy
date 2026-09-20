<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Gate\SlotReservationRepository;
use Platform\Contracts\SettingsPort;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ComputeAvailableCredits
{
    public function __construct(
        private SlotReservationRepository $slots,
        private SettingsPort $settings,
    ) {}

    /** @return numeric-string */
    public function execute(CreditAccount $account): string
    {
        $buffer = ModelSnapshot::numericFromScalar($this->settings->resolve(key: 'billing.overdraft_buffer_credits'));
        $ttlMinutes = ModelSnapshot::intFromScalar($this->settings->resolve(key: 'billing.reservation_ttl_minutes'));
        $reserved = ModelSnapshot::numericFromScalar(
            $this->slots->sumActiveEstimates(accountId: $account->id, ttlMinutes: $ttlMinutes),
        );

        return bcsub(bcadd($account->balance, $buffer, 4), $reserved, 4);
    }
}
