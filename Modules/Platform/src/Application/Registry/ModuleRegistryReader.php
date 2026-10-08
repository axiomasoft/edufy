<?php

declare(strict_types=1);

namespace Platform\Application\Registry;

use InvalidArgumentException;
use LogicException;
use Platform\Contracts\ModuleCatalog;
use RuntimeException;

/**
 * Validates and exposes the machine-readable block from docs/03_Dev/design/19_MODULE_MAP.md.
 *
 * @phpstan-type ModuleEntry array{
 *     name: string,
 *     module_short: string,
 *     namespace: string,
 *     path: string,
 *     depends_on: list<string>,
 *     owns_prefixes: list<string>,
 *     owns_tables: list<string>,
 *     not_owned: list<string>,
 *     packages: list<string>
 * }
 * @phpstan-type RegistryDocument array{modules: list<ModuleEntry>}
 */
final class ModuleRegistryReader implements ModuleCatalog
{
    /** @var list<ModuleEntry> */
    private array $modules;

    /** @var array<string, ModuleEntry> */
    private array $modulesByName;

    public static function fromProjectMap(): self
    {
        $path = base_path('docs/03_Dev/design/19_MODULE_MAP.md');

        return self::fromMarkdownFile($path);
    }

    public static function fromMarkdown(string $markdown): self
    {
        if (! preg_match('/```json\s*(\{.*?\})\s*```/s', $markdown, $matches)) {
            throw new InvalidArgumentException('Module registry: fenced JSON block not found.');
        }

        try {
            /** @var array<string, mixed> $document */
            $document = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('Module registry: invalid JSON — '.$exception->getMessage(), previous: $exception);
        }

        return new self($document);
    }

    public static function fromMarkdownFile(string $path): self
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Module registry: cannot read {$path}.");
        }

        return self::fromMarkdown($contents);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function __construct(array $document)
    {
        if (! isset($document['modules']) || ! is_array($document['modules'])) {
            throw new InvalidArgumentException('Module registry: top-level "modules" array is required.');
        }

        $modules = [];
        /** @var array<string, ModuleEntry> $byName */
        $byName = [];

        foreach ($document['modules'] as $index => $module) {
            if (! is_array($module)) {
                throw new InvalidArgumentException("Module registry: entry #{$index} must be an object.");
            }

            foreach (['name', 'module_short', 'namespace', 'path'] as $required) {
                if (! isset($module[$required]) || ! is_string($module[$required]) || $module[$required] === '') {
                    throw new InvalidArgumentException("Module registry: entry #{$index} missing string \"{$required}\".");
                }
            }

            foreach (['depends_on', 'owns_prefixes', 'owns_tables', 'not_owned', 'packages'] as $listKey) {
                if (! isset($module[$listKey]) || ! is_array($module[$listKey])) {
                    throw new InvalidArgumentException("Module registry: \"{$module['name']}\" missing list \"{$listKey}\".");
                }
            }

            /** @var ModuleEntry $module */
            $name = $module['name'];

            if (isset($byName[$name])) {
                throw new InvalidArgumentException("Module registry: duplicate module name \"{$name}\".");
            }

            $modules[] = $module;
            $byName[$name] = $module;
        }

        $this->modules = $modules;
        $this->modulesByName = $byName;
    }

    /** @return list<ModuleEntry> */
    public function modules(): array
    {
        return $this->modules;
    }

    /** @return array<string, ModuleEntry> */
    public function modulesByName(): array
    {
        return $this->modulesByName;
    }

    public function hasModule(string $name): bool
    {
        return isset($this->modulesByName[$name]);
    }

    /**
     * @return list<string>
     */
    public function moduleNames(): array
    {
        return array_column($this->modules, 'name');
    }

    /**
     * Resolves the owning module for a physical table name.
     *
     * @throws LogicException when ownership is ambiguous
     */
    public function ownerOfTable(string $table): ?string
    {
        $owners = [];

        foreach ($this->modules as $module) {
            if (in_array($table, $module['owns_tables'], true)) {
                $owners[] = $module['name'];
            }
        }

        if (count($owners) > 1) {
            throw new LogicException("Table ownership: ambiguous exact owners for {$table}: ".implode(', ', $owners));
        }

        if ($owners !== []) {
            return $owners[0];
        }

        foreach ($this->modules as $module) {
            if (in_array($table, $module['not_owned'], true)) {
                continue;
            }

            foreach ($module['owns_prefixes'] as $prefix) {
                if ($prefix !== '' && str_starts_with($table, $prefix)) {
                    $owners[] = $module['name'];
                    break;
                }
            }
        }

        $owners = array_values(array_unique($owners));

        if (count($owners) > 1) {
            throw new LogicException("Table ownership: ambiguous prefix owners for {$table}: ".implode(', ', $owners));
        }

        return $owners[0] ?? null;
    }

    /**
     * @return null|string Human-readable violation, null when the module may access the table
     */
    public function tableAccessViolation(string $module, string $table): ?string
    {
        if (! $this->hasModule($module)) {
            return "module {$module} is not registered";
        }

        $definition = $this->modulesByName[$module];

        if (in_array($table, $definition['not_owned'], true)) {
            return "table {$table} is explicitly not owned by {$module}";
        }

        try {
            $owner = $this->ownerOfTable($table);
        } catch (LogicException $exception) {
            return $exception->getMessage();
        }

        if ($owner === $module) {
            return null;
        }

        if ($owner === null) {
            return "table {$table} has no owner in the module registry";
        }

        return "table {$table} belongs to {$owner}";
    }
}
