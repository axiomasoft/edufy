<?php

declare(strict_types=1);

namespace Edufy\Outbox\Integration;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Client of the technical `integration` schema (B1.1, contracts.md E1/R2). Only the narrow role-bound SQL functions
 * are reachable (database/integration/integration.sql): the runtime LOGIN has EXECUTE on int_append/int_claim/int_ack/
 * int_retry and no privilege on any integration table, so there is no general DML and no read of another consumer's
 * payload. The caller's service is the database session user (<schema>_runtime), never a parameter.
 */
final readonly class IntegrationClient
{
    /**
     * Appends the E1 envelope of this service's event. Idempotent on (producer, event_id): a repeated append returns
     * the catalog version pinned at the first append and creates no delivery.
     *
     * @param  array<string, mixed>  $envelope
     */
    public function append(array $envelope, ?string $schoolId): int
    {
        $row = DB::selectOne('select integration.int_append(?::uuid, ?, ?, ?::uuid, ?::jsonb) as catalog_version', [
            $envelope['event_id'] ?? null, $envelope['name'] ?? null, $envelope['version'] ?? null, $schoolId,
            json_encode($envelope, JSON_THROW_ON_ERROR),
        ]);
        $version = is_object($row) ? ($row->catalog_version ?? null) : null;
        if (! is_int($version) && ! (is_string($version) && ctype_digit($version))) {
            throw new LogicException('integration.int_append returned no catalog version.');
        }

        return (int) $version;
    }

    /** @return list<array{delivery_id: int, event_id: string, envelope: array<string, mixed>, attempts: int, lease_token: string}> */
    public function claim(string $consumerKey, int $limit = 50, int $leaseSeconds = 60): array
    {
        $out = [];
        foreach (DB::select('select delivery_id, event_id, envelope, attempts, lease_token from integration.int_claim(?, ?, ?)', [$consumerKey, $limit, $leaseSeconds]) as $row) {
            /** @var array<string, mixed> $envelope */
            $envelope = json_decode((string) $row->envelope, true, flags: JSON_THROW_ON_ERROR);
            $out[] = ['delivery_id' => (int) $row->delivery_id, 'event_id' => (string) $row->event_id, 'envelope' => $envelope,
                'attempts' => (int) $row->attempts, 'lease_token' => (string) $row->lease_token];
        }

        return $out;
    }

    public function ack(int $deliveryId, string $leaseToken): bool
    {
        return (bool) (DB::selectOne('select integration.int_ack(?, ?::uuid) as ok', [$deliveryId, $leaseToken])->ok ?? false);
    }

    public function retry(int $deliveryId, string $leaseToken, int $delaySeconds, string $errorType): bool
    {
        return (bool) (DB::selectOne('select integration.int_retry(?, ?::uuid, ?, ?) as ok', [$deliveryId, $leaseToken, $delaySeconds, $errorType])->ok ?? false);
    }
}
