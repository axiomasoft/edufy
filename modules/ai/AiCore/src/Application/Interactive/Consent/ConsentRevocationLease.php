<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class ConsentRevocationLease
{
    public const string DEFAULT_KEY = 'biometric_consent_revocations';

    public const int DEFAULT_TTL_SECONDS = 30;

    public const int MIN_TTL_SECONDS = 5;

    public const int MAX_TTL_SECONDS = 300;

    public function acquire(
        string $leaseKey = self::DEFAULT_KEY,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        string $ownerLabel = 'worker',
    ): string {
        $this->assertValidTtl($ttlSeconds);
        $token = (string) Str::uuid7();
        $label = mb_substr(trim($ownerLabel), 0, 120);

        $row = DB::selectOne(
            <<<'SQL'
            INSERT INTO ai_consent_worker_leases (
                lease_key, owner_token, owner_label, acquired_at, heartbeat_at, lease_expires_at
            )
            VALUES (
                ?, ?::uuid, ?, clock_timestamp(), clock_timestamp(),
                clock_timestamp() + make_interval(secs => ?)
            )
            ON CONFLICT (lease_key) DO UPDATE
                SET owner_token      = EXCLUDED.owner_token,
                    owner_label      = EXCLUDED.owner_label,
                    acquired_at      = clock_timestamp(),
                    heartbeat_at     = clock_timestamp(),
                    lease_expires_at = clock_timestamp() + make_interval(secs => ?)
                WHERE ai_consent_worker_leases.lease_expires_at <= clock_timestamp()
            RETURNING owner_token
            SQL,
            [$leaseKey, $token, $label === '' ? 'worker' : $label, $ttlSeconds, $ttlSeconds],
            false,
        );

        if (! is_object($row) || strtolower((string) ($row->owner_token ?? '')) !== strtolower($token)) {
            throw new RuntimeException('Biometric consent worker lease is already held by another active owner.');
        }

        return $token;
    }

    public function renew(
        string $token,
        string $leaseKey = self::DEFAULT_KEY,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): bool {
        $this->assertValidTtl($ttlSeconds);

        $affected = DB::affectingStatement(
            <<<'SQL'
            UPDATE ai_consent_worker_leases
            SET heartbeat_at     = clock_timestamp(),
                lease_expires_at = clock_timestamp() + make_interval(secs => ?)
            WHERE lease_key = ?
              AND owner_token = ?::uuid
              AND lease_expires_at > clock_timestamp()
            SQL,
            [$ttlSeconds, $leaseKey, $token],
        );

        return $affected === 1;
    }

    public function isHeldBy(string $token, string $leaseKey = self::DEFAULT_KEY): bool
    {
        $row = DB::selectOne(
            <<<'SQL'
            SELECT 1 AS held
            FROM ai_consent_worker_leases
            WHERE lease_key = ?
              AND owner_token = ?::uuid
              AND lease_expires_at > clock_timestamp()
            SQL,
            [$leaseKey, $token],
            false,
        );

        return is_object($row);
    }

    public function release(string $token, string $leaseKey = self::DEFAULT_KEY): bool
    {
        $affected = DB::affectingStatement(
            'DELETE FROM ai_consent_worker_leases WHERE lease_key = ? AND owner_token = ?::uuid',
            [$leaseKey, $token],
        );

        return $affected === 1;
    }

    public function applyFence(Builder $query, string $token, string $leaseKey = self::DEFAULT_KEY): Builder
    {
        return $query->whereExists(function (Builder $sub) use ($token, $leaseKey): void {
            $sub->select(DB::raw('1'))
                ->from('ai_consent_worker_leases')
                ->where('lease_key', $leaseKey)
                ->whereRaw('owner_token = ?::uuid', [$token])
                ->whereRaw('lease_expires_at > clock_timestamp()')
                // Serialize takeover with this carrier update, including its reconciliation audit.
                ->sharedLock();
        });
    }

    private function assertValidTtl(int $ttlSeconds): void
    {
        if ($ttlSeconds < self::MIN_TTL_SECONDS || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw new InvalidArgumentException(
                sprintf('Consent worker lease TTL must be between %d and %d seconds.', self::MIN_TTL_SECONDS, self::MAX_TTL_SECONDS)
            );
        }
    }
}
