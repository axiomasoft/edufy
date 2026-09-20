<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Illuminate\Database\Connection;

/** Per-connection cache for school_id column presence; not tenant identity. */
final class TenantSchoolColumnMetadataCache
{
    /** @var array<string, array<string, bool>> */
    private array $hasSchoolColumn = [];

    public function hasSchoolColumn(Connection $connection, string $table): bool
    {
        $connectionName = $connection->getName() ?? 'connection:'.spl_object_id($connection);

        if (array_key_exists($table, $this->hasSchoolColumn[$connectionName] ?? [])) {
            return $this->hasSchoolColumn[$connectionName][$table];
        }

        $present = $connection->getSchemaBuilder()->hasColumn(table: $table, column: 'school_id');
        $this->hasSchoolColumn[$connectionName][$table] = $present;

        return $present;
    }

    public function forgetConnection(string $connectionName): void
    {
        unset($this->hasSchoolColumn[$connectionName]);
    }

    public function forgetTable(string $connectionName, string $table): void
    {
        unset($this->hasSchoolColumn[$connectionName][$table]);
    }

    public function flush(): void
    {
        $this->hasSchoolColumn = [];
    }
}
