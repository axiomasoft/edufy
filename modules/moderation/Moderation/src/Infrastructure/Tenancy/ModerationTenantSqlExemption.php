<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Illuminate\Database\Connection;
use Moderation\Application\Reconcile\OrphanReferences;
use Moderation\Infrastructure\Audit\LocalAuditReadFeed;
use Moderation\Infrastructure\Lifecycle\ModerationRetentionHoldReader;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;

/** The retention hold reader reads its own holds across schools; the teaching-sanction lookup answers one person's blocking sanction regardless of the school (former inline branches of the platform guard, review A F1). */
final class ModerationTenantSqlExemption extends OwnerFrameSqlExemption
{
    protected function selectFramePrefixes(): array
    {
        return [
            ModerationRetentionHoldReader::class,
            // the platform reconcile job reads K1 account columns across schools (report only, no writes).
            OrphanReferences::class,
            // the owner-local audit feed filters carrier_audit by the current school itself.
            LocalAuditReadFeed::class,
        ];
    }

    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, Connection $connection): bool
    {
        if ($table !== 'mod_sanctions') {
            return false;
        }
        foreach ($frames as $frame) {
            if (($frame['class'] ?? '') === ActiveTeachingSanctionLookup::class && in_array($frame['function'] ?? '', ['hasBlockingSanction', 'blockingSanctionIds'], true)) {
                return true;
            }
        }

        return false;
    }
}
