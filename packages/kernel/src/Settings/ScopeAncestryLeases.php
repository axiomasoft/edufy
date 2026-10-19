<?php

declare(strict_types=1);

namespace Edufy\Kernel\Settings;

use Closure;
use LogicException;

/**
 * Owner-registered scope tables whose ancestry columns (the parent scope of a school/region …) may only change under
 * the exclusive ancestry lease that settings/retention readers take shared ('settings-ancestry:<level>:<id>',
 * PostgreSQL advisory lock of the shared database). The runtime SQL guard enforces it for every registered table.
 */
final class ScopeAncestryLeases
{
    public const string LOCK_PREFIX = 'settings-ancestry';

    /** @var array<string, array{level: string, columns: list<string>, owner: class-string}> */
    private array $tables = [];

    public function __construct(private readonly ?Closure $allowsClass = null) {}

    /**
     * @param  class-string  $owner
     * @param  list<string>  $columns  ancestry columns of the table
     */
    public function register(string $owner, string $table, string $level, array $columns): void
    {
        if ($this->allowsClass === null || ($this->allowsClass)($owner) !== true) {
            throw new LogicException('Scope ancestry lease requires a selected-owner class.');
        }
        foreach ([$table, $level, ...$columns] as $name) {
            if (! is_string($name) || preg_match('/^[a-z_][a-z0-9_]*$/', $name) !== 1) {
                throw new LogicException('Scope ancestry lease names must be lower-case identifiers.');
            }
        }
        if ($columns === [] || isset($this->tables[$table])) {
            throw new LogicException("Scope ancestry lease for '{$table}' must be unique and name its columns.");
        }
        $this->tables[$table] = ['level' => $level, 'columns' => array_values($columns), 'owner' => $owner];
    }

    /** @return array<string, array{level: string, columns: list<string>, owner: class-string}> */
    public function tables(): array
    {
        return $this->tables;
    }
}
