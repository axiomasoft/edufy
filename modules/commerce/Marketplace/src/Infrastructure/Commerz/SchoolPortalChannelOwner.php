<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz;

use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Outbox and checkout resolve ownership before they can select a school frame. */
final class SchoolPortalChannelOwner extends OwnerFrameSqlExemption
{
    private const string LOOKUP = 'select school_id from mkt_school_portals where channel_id = ?';

    public static function forChannel(string $channel): ?string
    {
        $school = DB::scalar(self::LOOKUP, [$channel]);
        $context = app(TenantContextResolver::class);
        if ($school !== null && $context->currentOrNull()?->type === 'school') {
            $context->assertKey(new TenantKey('school', $school));
        }

        return $school;
    }

    protected function selectFramePrefixes(): array
    {
        return [];
    }

    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, Connection $connection): bool
    {
        return $table === 'mkt_school_portals' && $sql === self::LOOKUP
            && count($bindings) === 1 && Str::isUuid($bindings[0])
            && array_any($frames, static fn (array $frame): bool =>
                ($frame['class'] ?? null) === self::class && $frame['function'] === 'forChannel');
    }
}
