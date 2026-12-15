<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Gate;

use Billing\Application\Ports\AdmissionMetrics;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Support\Facades\Cache;

final readonly class GateMetrics implements AdmissionMetrics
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
        // Admission counters aggregate all accounts, including platform wire calls.
        $cache = Cache::store('central');
        $cache->add($key, 0);
        $cache->increment($key);
    }

    public function dailyDenials(): int
    {
        return ModelSnapshot::intFromScalar(Cache::store('central')->get($this->dailyKey(prefix: 'billing.gate.denials'), 0));
    }

    public function dailyExpiredReservations(): int
    {
        return ModelSnapshot::intFromScalar(
            Cache::store('central')->get($this->dailyKey(prefix: 'billing.gate.expired_reservations'), 0),
        );
    }

    private function dailyKey(string $prefix): string
    {
        return $prefix.'.'.now()->format('Y-m-d');
    }
}
