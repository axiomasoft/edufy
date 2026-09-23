<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Metrics;

use Illuminate\Support\Facades\Cache;
use Platform\Domain\Models\ModelSnapshot;

final readonly class BillingMetrics
{
    public function recordChainBreak(): void
    {
        $this->incrementDaily(prefix: 'billing.reconcile.chain_breaks');
    }

    public function recordTailRowsRead(int $count): void
    {
        $key = $this->dailyKey(prefix: 'billing.reconcile.tail_rows');
        Cache::put($key, ModelSnapshot::intFromScalar(Cache::get($key, 0)) + $count);
    }

    public function recordCheckpointAgeHours(float $hours): void
    {
        Cache::put($this->dailyKey(prefix: 'billing.reconcile.checkpoint_age_hours'), $hours);
    }

    public function recordBijectionRepair(): void
    {
        $this->incrementDaily(prefix: 'billing.reconcile.bijection_repairs');
    }

    public function dailyChainBreaks(): int
    {
        return ModelSnapshot::intFromScalar(
            Cache::get($this->dailyKey(prefix: 'billing.reconcile.chain_breaks'), 0),
        );
    }

    public function dailyTailRowsRead(): int
    {
        return ModelSnapshot::intFromScalar(
            Cache::get($this->dailyKey(prefix: 'billing.reconcile.tail_rows'), 0),
        );
    }

    public function checkpointAgeHours(): ?float
    {
        $value = Cache::get($this->dailyKey(prefix: 'billing.reconcile.checkpoint_age_hours'));

        return is_numeric($value) ? (float) $value : null;
    }

    public function dailyBijectionRepairs(): int
    {
        return ModelSnapshot::intFromScalar(
            Cache::get($this->dailyKey(prefix: 'billing.reconcile.bijection_repairs'), 0),
        );
    }

    private function incrementDaily(string $prefix): void
    {
        $key = $this->dailyKey(prefix: $prefix);
        if (! Cache::has($key)) {
            Cache::put($key, 0);
        }
        Cache::increment($key);
    }

    private function dailyKey(string $prefix): string
    {
        return $prefix.'.'.now()->format('Y-m-d');
    }
}
