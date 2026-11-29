<?php

declare(strict_types=1);

namespace Edufy\Runtime\Observability;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

/**
 * Transport metrics from the service's own schema and its role-scoped delivery diagnostics.
 * Exposes counts and ages only.
 */
final readonly class CarrierMetrics
{
    public function __construct(private DatabaseManager $db) {}

    /** @return array{pending: int, delivering: int, dead: int, oldest_unsent_age_seconds: int}|null null when the service has no outbox table */
    public function outbox(): ?array
    {
        if (! Schema::hasTable('carrier_outbox')) {
            return null;
        }
        $row = $this->db->connection()->selectOne(
            "select count(*) filter (where status = 'pending') as pending,
                    count(*) filter (where status = 'delivering') as delivering,
                    count(*) filter (where status = 'dead') as dead,
                    coalesce(floor(extract(epoch from now() - min(occurred_at) filter (where status in ('pending', 'delivering')))), 0) as oldest
               from carrier_outbox
              where status = 'dead' or (relayed_at is null and status in ('pending', 'delivering'))"
        );

        return [
            'pending' => (int) $row->pending,
            'delivering' => (int) $row->delivering,
            'dead' => (int) $row->dead,
            'oldest_unsent_age_seconds' => (int) $row->oldest,
        ];
    }

    /** @return array{processed_total: int, processed_last_hour: int}|null null when the service has no inbox table */
    public function inbox(): ?array
    {
        if (! Schema::hasTable('carrier_inbox')) {
            return null;
        }
        $row = $this->db->connection()->selectOne(
            "select count(*) as total, count(*) filter (where processed_at > now() - interval '1 hour') as recent from carrier_inbox"
        );

        return ['processed_total' => (int) $row->total, 'processed_last_hour' => (int) $row->recent];
    }

    /**
     * @return array{
     *     pending_ready: int,
     *     pending_out_of_order: int,
     *     leased: int,
     *     dead_exhausted: int,
     *     dead_quarantined: int,
     *     oldest_pending_age_seconds: int
     * }|null
     */
    public function consumerDeliveries(): ?array
    {
        try {
            $row = $this->db->connection()->selectOne(
                'SELECT pending_ready, pending_out_of_order, leased, dead_exhausted, dead_quarantined, oldest_pending_age_seconds FROM integration.consumer_diagnostics_v1()'
            );
        } catch (QueryException $error) {
            if (in_array((string) ($error->errorInfo[0] ?? ''), ['42883', '3F000'], true)) {
                return null;
            }
            throw $error;
        }

        if ($row === null) {
            return null;
        }

        return [
            'pending_ready' => (int) $row->pending_ready,
            'pending_out_of_order' => (int) $row->pending_out_of_order,
            'leased' => (int) $row->leased,
            'dead_exhausted' => (int) $row->dead_exhausted,
            'dead_quarantined' => (int) $row->dead_quarantined,
            'oldest_pending_age_seconds' => max(0, (int) $row->oldest_pending_age_seconds),
        ];
    }
}
