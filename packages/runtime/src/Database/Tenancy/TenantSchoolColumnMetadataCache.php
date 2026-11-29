<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database\Tenancy;

use Illuminate\Database\Connection;
use LogicException;

/** Bounded per connection/schema/table/column cache for column presence. Not tenant identity. */
final class TenantSchoolColumnMetadataCache
{
    public const int LIMIT = 128;

    /** @var array<string, bool> */
    private array $entries = [];

    /** @var list<string> */
    private array $order = [];

    public function hasSchoolColumn(Connection $connection, string $table): bool
    {
        return $this->hasScopeColumn(connection: $connection, table: $table, column: 'school_id');
    }

    public function hasScopeColumn(Connection $connection, string $table, string $column): bool
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/D', $column) !== 1) {
            throw new LogicException('Кэш metadata SQL требует валидное имя scope-колонки.');
        }

        $key = $this->key(connection: $connection, table: $table, column: $column);

        if (array_key_exists($key, $this->entries)) {
            $this->touch(key: $key);

            return $this->entries[$key];
        }

        $present = $connection->getSchemaBuilder()->hasColumn(table: $table, column: $column);
        $this->store(key: $key, present: $present);

        return $present;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function forgetConnection(string $connectionName): void
    {
        $prefix = $connectionName."\0";
        foreach (array_keys($this->entries) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->entries[$key]);
            }
        }
        $this->compactOrder();
    }

    public function forgetTable(string $connectionName, string $table): void
    {
        foreach (array_keys($this->entries) as $key) {
            $parts = explode("\0", $key);
            if (count($parts) === 4 && $parts[0] === $connectionName && $parts[2] === $table) {
                unset($this->entries[$key]);
            }
        }
        $this->compactOrder();
    }

    public function flush(): void
    {
        $this->entries = [];
        $this->order = [];
    }

    public static function isDdl(string $sql): bool
    {
        return preg_match('/^\s*(alter|drop|create|truncate|comment|reindex)\b/i', $sql) === 1;
    }

    private function key(Connection $connection, string $table, string $column): string
    {
        $connectionName = $connection->getName() ?? 'connection:'.spl_object_id($connection);

        return $connectionName."\0".$this->schemaName(connection: $connection)."\0".$table."\0".$column;
    }

    private function schemaName(Connection $connection): string
    {
        $searchPath = $connection->getConfig('search_path');
        if (! is_string($searchPath) || trim($searchPath) === '') {
            throw new LogicException('Кэш metadata SQL требует явный search_path.');
        }

        $schema = trim(explode(',', $searchPath)[0]);
        if ($schema === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema) !== 1) {
            throw new LogicException('Кэш metadata SQL требует явный search_path.');
        }

        return $schema;
    }

    private function store(string $key, bool $present): void
    {
        $this->entries[$key] = $present;
        $this->touch(key: $key);
        while (count($this->entries) > self::LIMIT) {
            $oldest = array_shift($this->order);
            if (is_string($oldest)) {
                unset($this->entries[$oldest]);
            }
        }
    }

    private function touch(string $key): void
    {
        $kept = [];
        foreach ($this->order as $existing) {
            if ($existing !== $key && array_key_exists($existing, $this->entries)) {
                $kept[] = $existing;
            }
        }
        $kept[] = $key;
        $this->order = $kept;
    }

    private function compactOrder(): void
    {
        $kept = [];
        foreach ($this->order as $key) {
            if (array_key_exists($key, $this->entries)) {
                $kept[] = $key;
            }
        }
        $this->order = $kept;
    }
}
