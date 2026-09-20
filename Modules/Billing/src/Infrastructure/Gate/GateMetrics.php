<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Gate;

use Illuminate\Support\Facades\Cache;
use Platform\Domain\Models\ModelSnapshot;

final readonly class GateMetrics
{
    public function recordDenial(): void
    {
        $this->incrementDaily(prefix: 'billing.gate.denials');
    }

    public function recordExpiredReservation(): void
    {
        $this->incrementDaily(prefix: 'billing.gate.expired_reservations');
    }

    private function incrementDaily(string $prefix): void
    {
        $key = $this->dailyKey(prefix: $prefix);
        if (! Cache::has($key)) {
            Cache::put($key, 0);
        }
        Cache::increment($key);
    }

    public function dailyDenials(): int
    {
        return ModelSnapshot::intFromScalar(Cache::get($this->dailyKey(prefix: 'billing.gate.denials'), 0));
    }

    public function dailyExpiredReservations(): int
    {
        return ModelSnapshot::intFromScalar(
            Cache::get($this->dailyKey(prefix: 'billing.gate.expired_reservations'), 0),
        );
    }

    private function dailyKey(string $prefix): string
    {
        return $prefix.'.'.now()->format('Y-m-d');
    }
}
