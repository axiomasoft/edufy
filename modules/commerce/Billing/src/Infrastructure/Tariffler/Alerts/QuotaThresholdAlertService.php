<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Alerts;

use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Tariffler\Evaluators\EdufyAiCreditsPolicyEvaluator;
use Billing\Infrastructure\Tariffler\Relay\DeliveryStore;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tariffler\Quotas\Funding\MinorUnits;

final class QuotaThresholdAlertService
{
    public function observeWindow(string $space, string $window): void
    {
        // Recover the policy selected at reserve and fold replacement facts once per account and window.
        $rows = DB::connection('commerce')->select(<<<'SQL'
            WITH work AS (
                SELECT route.account_id, r.id, s.body, t.params_json, r.snapshot_id, route.created_at
                FROM trf_window_work w
                JOIN trf_reservations r ON (r.space_id, r.id) = (w.space_id, w.reservation_id)
                JOIN bil_reservation_routing route ON route.reservation_id = r.id
                JOIN trf_decision_snapshots s ON (s.space_id, s.id) = (r.space_id, r.snapshot_id)
                JOIN trf_plan_terms t ON t.space_id = s.space_id AND t.id = (s.body->'coverage'->>'term_id')::uuid
                WHERE w.space_id = ? AND w.stream_window_id = ? AND t.feature_key = 'ai.credits'
            ), policies AS (
                SELECT DISTINCT ON (account_id) account_id, params_json->>'overage_ux_mode' AS mode,
                    body->>'limit_minor' AS quota FROM work ORDER BY account_id, created_at DESC, id DESC
            ), facts AS (
                SELECT DISTINCT ON (v.source_ref, v.fact_id) w.account_id, v.quantity
                FROM work w JOIN trf_usage_revisions v ON v.space_id = ? AND v.snapshot_id = w.snapshot_id
                ORDER BY v.source_ref, v.fact_id, v.revision DESC
            )
            SELECT p.*, a.holder_type, a.holder_id, (win.starts_at AT TIME ZONE 'UTC')::date AS period_start, sum(f.quantity)::text AS consumed
            FROM policies p JOIN facts f USING (account_id) JOIN bil_credit_accounts a ON a.id = p.account_id
            JOIN trf_stream_windows win ON win.space_id = ? AND win.id = ?
            WHERE p.quota IS NOT NULL GROUP BY win.starts_at, p.account_id, p.mode, p.quota, a.holder_type, a.holder_id
            SQL, [$space, $window, $space, $space, $window]);
        foreach ($rows as $row) {
            $scope = in_array($row->holder_type, ['school', ...CreditAccount::SCHOOL_HOLDER_TYPES], true)
                ? new TenantKey('school', $row->holder_id) : TenantKey::platform();
            app(TenantContext::class)->runFor($scope, fn () => $this->evaluate($row->account_id, $window, $row->quota, $row->consumed, $row->mode, $row->period_start));
        }
    }

    public function evaluate(string $account, string $window, string $granted, string $consumed, string $mode, string $periodStart): void
    {
        MinorUnits::validate($granted);
        MinorUnits::validate($consumed);
        if (! in_array($mode, EdufyAiCreditsPolicyEvaluator::OVERAGE_MODES, true)
            || ! Uuid::isValid($account) || ! Uuid::isValid($window)) {
            throw new DomainException('invalid_quota_alert');
        }
        if ($granted === '0') {
            return;
        }
        $db = DB::connection('commerce');
        foreach ([80, 95, 100] as $threshold) {
            if (bccomp(bcmul($consumed, '100', 0), bcmul($granted, (string) $threshold, 0), 0) < 0) {
                break;
            }
            $db->transaction(function () use ($db, $account, $window, $threshold, $granted, $consumed, $mode, $periodStart) {
                $identity = [$account, $window, $threshold];
                $id = Uuid::uuid5(Uuid::NAMESPACE_URL, json_encode($identity, JSON_THROW_ON_ERROR))->toString();
                if (! $db->table('trf_delivery_receipts')->insertOrIgnore(['space_id' => config('tariffler.space_id'),
                    'consumer_key' => 'billing.quota_threshold.v2', 'event_id' => $id])) {
                    return;
                }
                $payload = ['account_ref' => $account, 'window_id' => $window, 'threshold_percent' => $threshold,
                    'granted_minor' => $granted, 'consumed_minor' => $consumed, 'overage_ux_mode' => $mode];
                $payload['account_id'] = $account;
                DeliveryStore::publish('billing.balance.low', 2, $identity, $payload + [
                    'balance_after' => bcdiv(bcsub($granted, $consumed, 0), '10000', 4),
                    'threshold' => bcdiv(bcmul($granted, (string) (100 - $threshold), 0), '1000000', 6),
                ]);
                DeliveryStore::publish('billing.burn.threshold', 2, $identity, $payload + [
                    'period_start' => $periodStart,
                    'percent_used' => bcdiv(bcmul($consumed, '100', 0), $granted, 4),
                    'grant_amount' => bcdiv($granted, '10000', 4), 'consumed_amount' => bcdiv($consumed, '10000', 4),
                ]);
            });
        }
    }
}
