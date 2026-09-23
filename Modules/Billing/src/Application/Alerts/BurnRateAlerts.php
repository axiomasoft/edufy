<?php

declare(strict_types=1);

namespace Billing\Application\Alerts;

use Billing\Application\Grants\ComputeGrantRemainder;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Events\CreditBurnRateAlert;
use Billing\Domain\Models\CreditEntry;
use Illuminate\Support\Facades\Cache;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;

final readonly class BurnRateAlerts
{
    public function __construct(
        private ComputeGrantRemainder $grantRemainder,
        private SettingsPort $settings,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    public function afterConsume(string $accountId): void
    {
        $periodKey = now()->format('Y-m');
        $grantEntry = CreditEntry::query()
            ->where('account_id', $accountId)
            ->where('entry_type', CreditEntryType::PlanGrant->value)
            ->where('period_key', $periodKey)
            ->first();

        if ($grantEntry === null) {
            return;
        }

        $grantAmount = (float) $grantEntry->delta;
        if ($grantAmount <= 0) {
            return;
        }

        $remainder = (float) $this->grantRemainder->execute(accountId: $accountId, periodKey: $periodKey);
        $consumed = max(0.0, $grantAmount - $remainder);
        $percentUsed = ($consumed / $grantAmount) * 100;

        $thresholds = $this->settings->resolve(key: 'billing.burn_alert_thresholds');
        if (! is_array($thresholds)) {
            return;
        }

        foreach ($thresholds as $threshold) {
            if (! is_numeric($threshold)) {
                continue;
            }

            $thresholdValue = (int) $threshold;
            if ($percentUsed < $thresholdValue) {
                continue;
            }

            $cacheKey = "billing.burn_alert.{$accountId}.{$periodKey}.{$thresholdValue}";
            if (Cache::has($cacheKey)) {
                continue;
            }

            Cache::put($cacheKey, true, now()->addDays(40));

            $this->events->publish(new CreditBurnRateAlert(
                tenant: $this->tenant,
                registry: $this->registry,
                payload: [
                    'account_id' => $accountId,
                    'period_start' => $periodKey.'-01',
                    'threshold_percent' => $thresholdValue,
                    'percent_used' => round($percentUsed, 2),
                    'grant_amount' => $grantAmount,
                    'consumed_amount' => $consumed,
                ],
            ));
        }
    }
}
