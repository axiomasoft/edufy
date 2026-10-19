<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Related-school child carrier without its own school_id: participants are reached only through scoped models,
 * filtered by their school event (former inline branch of the platform guard, review A F1).
 */
final class SchoolOrgTenantSqlCarrierRule implements TenantSqlCarrierRule
{
    public function tables(): array
    {
        return ['org_school_event_participants'];
    }

    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool
    {
        if ($tenant->key()->storedId() === null) {
            throw new LogicException('Related-school SQL requires a school.');
        }
        $insert = preg_match('/^\s*insert/i', $sql) === 1;
        if (! $insert) {
            if (preg_match("/\b(or|union|with)\b|'/i", $sql) === 1) {
                throw new LogicException('Ambiguous related-school SQL requires an owning repository.');
            }
            preg_match_all('/\b(?:from|join|update)\s+"?'.preg_quote($table, '/').'"?\b/i', $sql, $occurrences);
            if (count($occurrences[0]) !== 1) {
                throw new LogicException('Related-school SQL requires one scoped occurrence per carrier.');
            }
        }
        $modelWrite = false;
        $builder = false;
        foreach ($frames as $frame) {
            $class = $frame['class'] ?? '';
            $builder = $builder || $class === Builder::class;
            $modelWrite = $modelWrite || $class === Model::class && in_array($frame['function'] ?? '', ['performInsert', 'performUpdate', 'performDeleteOnModel'], true);
        }
        $childFilter = '/"org_school_event_participants"\."event_id" in \(select "id" from "org_school_events"/i';
        if (! $builder && ! $modelWrite || (! $modelWrite && ! $insert && preg_match($childFilter, $sql) !== 1)) {
            throw new LogicException('Raw related-school access outside scoped models is forbidden.');
        }

        return true;
    }
}
