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
            return $checks + ['outbox' => ['status' => 'fail']];
        }
        if ($outbox === null) {
            return $checks;
        }
        $maxAge = (int) $config->get('runtime.readiness.outbox_max_age_seconds', 300);
        $maxDead = (int) $config->get('runtime.readiness.dead_max', 0);

        return $checks + [
            'outbox_age' => ['status' => $outbox['oldest_unsent_age_seconds'] > $maxAge ? 'fail' : 'ok', 'seconds' => $outbox['oldest_unsent_age_seconds'], 'max' => $maxAge],
            'outbox_dead' => ['status' => $outbox['dead'] > $maxDead ? 'fail' : 'ok', 'count' => $outbox['dead'], 'max' => $maxDead],
        ];
    }
}
