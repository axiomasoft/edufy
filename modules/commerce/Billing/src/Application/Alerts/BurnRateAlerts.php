<?php

declare(strict_types=1);

namespace Billing\Application\Alerts;

use Billing\Application\Grants\ComputeGrantRemainder;
use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Events\CreditBurnRateAlert;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;

final readonly class BurnRateAlerts
{
    public function __construct(
        private ComputeGrantRemainder|false|null $grantRemainder = null,
        private SettingsPort|false|null $settings = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function afterConsume(string $accountId): void
    {
        OwnerAdmission::require('commerce.application.alerts.burnratealerts.afterConsume');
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

        $remainder = (float) OwnerAdmission::resolve($this->grantRemainder, ComputeGrantRemainder::class)->execute(accountId: $accountId, periodKey: $periodKey);
        $consumed = max(0.0, $grantAmount - $remainder);
        $percentUsed = ($consumed / $grantAmount) * 100;

        $thresholds = OwnerAdmission::resolve($this->settings, SettingsPort::class)->resolve(key: 'billing.burn_alert_thresholds');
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
            if (Cache::store('central')->has($cacheKey)) {
                continue;
            }

            Cache::store('central')->put($cacheKey, true, now()->addDays(40));

            OwnerAdmission::resolve($this->events, EventBus::class)->publish(new CreditBurnRateAlert(
                tenant: OwnerAdmission::resolve($this->tenant, TenantContext::class),
                registry: OwnerAdmission::resolve($this->registry, EventRegistry::class),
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
