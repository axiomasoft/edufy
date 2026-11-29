<?php

declare(strict_types=1);

namespace Edufy\Runtime\Observability;

use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Schema;

/**
 * Own-schema transport metrics (carrier outbox/inbox). Reads only the service's search_path; never calls other
 * services, never issues DDL, and exposes counts and ages only (no payloads, ids or database errors).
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
}
