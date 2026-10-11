<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Audit;

use DateTimeImmutable;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\Platform\AuditReadFeed;

/**
 * C5.1: moderation read events are written by the owner-local AuditPort into its own carrier_audit (B4.1), so the
 * detector of invalid pending-snapshot reads inspects that local feed, not the Platform audit table. Rows are limited
 * to the current school (or to rows without school in the platform scope).
 */
final readonly class LocalAuditReadFeed implements AuditReadFeed
{
    public function __construct(private AuditPort $audit, private TenantContext $tenant) {}

    public function forAction(string $action): array
    {
        $school = $this->tenant->key()->storedId();
        $query = DB::table('carrier_audit')->where('action', $action)->orderBy('id');
        $school === null ? $query->whereNull('school_id') : $query->where('school_id', $school);
        $entries = [];
        foreach ($query->get(['id', 'created_at']) as $row) {
            $key = new AuditKey((int) $row->id, new DateTimeImmutable((string) $row->created_at));
            $record = $this->audit->find($key);
            if ($record !== null) {
                $entries[] = ['key' => $key, 'record' => $record];
            }
        }

        return $entries;
    }
}
