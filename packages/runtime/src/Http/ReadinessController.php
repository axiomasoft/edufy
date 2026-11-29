<?php

declare(strict_types=1);

namespace Edufy\Runtime\Http;

use Edufy\Runtime\Observability\CarrierMetrics;
use Edufy\Runtime\ServiceIdentity;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Readiness of this service only: its own schema and its own transport backlog. It never calls another service
 * (a neighbour outage must not take this service out of rotation) and never reports secrets, DSNs or driver errors.
 */
final class ReadinessController
{
    public function __invoke(ServiceIdentity $service, DatabaseManager $db, CarrierMetrics $metrics, Repository $config): JsonResponse
    {
        $checks = ['process' => ['status' => 'ok']];
        if ($config->get('runtime.schema') !== null) {
            $checks += $this->schemaChecks($db, $metrics, $config);
        }
        $ready = ! in_array('fail', array_column($checks, 'status'), true);

        return new JsonResponse(
            ['status' => $ready ? 'ready' : 'not_ready', 'service' => $service->id, 'checks' => $checks],
            $ready ? 200 : 503,
        );
    }

    /** @return array<string, array<string, mixed>> */
    private function schemaChecks(DatabaseManager $db, CarrierMetrics $metrics, Repository $config): array
    {
        try {
            $db->connection()->selectOne('select 1');
        } catch (Throwable) {
            return ['database' => ['status' => 'fail']];
        }
        $checks = ['database' => ['status' => 'ok']];
        try {
            $outbox = $metrics->outbox();
        } catch (Throwable) {
            $checks['outbox'] = ['status' => 'fail'];
            $outbox = null;
        }
        if ($outbox !== null) {
            $maxAge = (int) $config->get('runtime.readiness.outbox_max_age_seconds', 300);
            $maxDead = (int) $config->get('runtime.readiness.dead_max', 0);
            $checks += [
                'outbox_age' => ['status' => $outbox['oldest_unsent_age_seconds'] > $maxAge ? 'fail' : 'ok', 'seconds' => $outbox['oldest_unsent_age_seconds'], 'max' => $maxAge],
                'outbox_dead' => ['status' => $outbox['dead'] > $maxDead ? 'fail' : 'ok', 'count' => $outbox['dead'], 'max' => $maxDead],
            ];
        }

        try {
            $consumer = $metrics->consumerDeliveries();
        } catch (Throwable) {
            return $checks + ['consumer_deliveries' => ['status' => 'fail']];
        }
        if ($consumer === null) {
            return $checks;
        }

        $consumerMaxAge = (int) $config->get('runtime.readiness.consumer_max_age_seconds', 300);
        $consumerDeadMax = (int) $config->get('runtime.readiness.consumer_dead_max', 0);
        $quarantinedMax = $config->get('runtime.readiness.consumer_quarantined_max');
        $quarantinedFailed = is_numeric($quarantinedMax) && $consumer['dead_quarantined'] > (int) $quarantinedMax;

        return $checks + [
            'consumer_lag' => [
                'status' => $consumer['oldest_pending_age_seconds'] > $consumerMaxAge ? 'fail' : 'ok',
                'seconds' => $consumer['oldest_pending_age_seconds'],
                'max' => $consumerMaxAge,
            ],
            'consumer_dead' => [
                'status' => $consumer['dead_exhausted'] > $consumerDeadMax ? 'fail' : 'ok',
                'count' => $consumer['dead_exhausted'],
                'max' => $consumerDeadMax,
            ],
            'consumer_quarantined' => [
                'status' => $quarantinedFailed ? 'fail' : 'ok',
                'count' => $consumer['dead_quarantined'],
            ] + (is_numeric($quarantinedMax) ? ['max' => (int) $quarantinedMax] : []),
            'consumer_gap' => ['status' => 'ok', 'count' => $consumer['pending_out_of_order']],
        ];
    }
}
