<?php

declare(strict_types=1);

namespace Platform\Application\Registry;

use InvalidArgumentException;
use LogicException;
use Platform\Contracts\ModuleCatalog;
use RuntimeException;

/**
 * Exposes the canonical module manifest; Markdown parsing is fixture compatibility only.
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

    /** @var null|array<string, string> Exact production ownership; null for legacy fixtures. */
    private ?array $exactTableOwners = null;

    public static function fromProjectMap(): self
    {
        // apps/<service>: the service's own catalog slice (tools/bin/workspace manifest --write);
        // legacy workspace root: the workspace-wide manifest.
        $app = base_path('bootstrap/catalog/modules.json');

        return self::fromJsonFile(is_file($app) ? $app : base_path('architecture/manifests/modules.json'));
    }

    public static function fromJsonFile(string $path): self
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Module registry: cannot read {$path}.");
        }

        $document = self::decodeJson($contents);
        $ownershipJson = null;

        if (($document['table_access_mode'] ?? null) === 'explicit') {
            if (($document['table_ownership_manifest'] ?? null) !== 'data-ownership.json') {
                throw new InvalidArgumentException('Module registry: explicit ownership requires data-ownership.json.');
            }

            $ownershipPath = dirname($path).'/data-ownership.json';
            $ownershipJson = file_get_contents($ownershipPath);

            if ($ownershipJson === false) {
                throw new RuntimeException("Module registry: cannot read {$ownershipPath}.");
            }
        }

        return self::fromJson($contents, $ownershipJson);
    }

    public static function fromJson(string $json, ?string $tableOwnershipJson = null): self
    {
        $document = self::decodeJson($json);

        if (($document['schema_version'] ?? null) !== 1) {
            throw new InvalidArgumentException('Module registry: unsupported or missing schema_version.');
        }

        if (($document['catalog_version'] ?? null) !== 1) {
            throw new InvalidArgumentException('Module registry: unsupported or missing catalog_version.');
        }

        if (($document['table_access_mode'] ?? null) !== 'explicit'
            || ($document['table_ownership_manifest'] ?? null) !== 'data-ownership.json'
            || $tableOwnershipJson === null) {
            throw new InvalidArgumentException('Module registry: explicit table ownership document is required.');
        }

        $reader = new self($document);
        $reader->loadExactTableOwners($tableOwnershipJson);

        return $reader;
    }

    public static function fromMarkdown(string $markdown): self
    {
        if (! preg_match('/```json\s*(\{.*?\})\s*```/s', $markdown, $matches)) {
            throw new InvalidArgumentException('Module registry: fenced JSON block not found.');
        }

        return new self(self::decodeJson($matches[1]));
    }

    public static function fromMarkdownFile(string $path): self
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Module registry: cannot read {$path}.");
        }

        return self::fromMarkdown($contents);
    }

    /** @return array<string, mixed> */
    private static function decodeJson(string $json): array
    {
        try {
            $document = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('Module registry: invalid JSON — '.$exception->getMessage(), previous: $exception);
        }

        if (! is_array($document) || array_is_list($document)) {
            throw new InvalidArgumentException('Module registry: top-level object is required.');
        }

        return $document;
    }

    private function loadExactTableOwners(string $json): void
    {
        $document = self::decodeJson($json);

        if (($document['schema_version'] ?? null) !== 1 || ! isset($document['objects']) || ! is_array($document['objects']) || ! array_is_list($document['objects'])) {
            throw new InvalidArgumentException('Module registry: invalid data ownership schema or objects array.');
        }

        $owners = [];

        foreach ($document['objects'] as $object) {
            if (! is_array($object) || ! isset($object['kind'])) {
                throw new InvalidArgumentException('Module registry: invalid data ownership object.');
            }

            if ($object['kind'] !== 'table') {
                continue;
            }

            $name = $object['name'] ?? null;
            $owner = $object['owner_module'] ?? null;

            if (! is_string($name) || $name === '' || ! is_string($owner) || ! $this->hasModule($owner)) {
                throw new InvalidArgumentException('Module registry: table requires a name and registered owner.');
            }

            if (isset($owners[$name])) {
                throw new InvalidArgumentException("Module registry: duplicate exact table ownership for {$name}.");
            }

            $owners[$name] = $owner;
        }

        if ($owners === []) {
            throw new InvalidArgumentException('Module registry: exact table ownership cannot be empty.');
        }

        $this->exactTableOwners = $owners;
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function __construct(array $document)
    {
        if (! isset($document['modules']) || ! is_array($document['modules']) || ! array_is_list($document['modules'])) {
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
                if (! isset($module[$listKey]) || ! is_array($module[$listKey]) || ! array_is_list($module[$listKey])) {
                    throw new InvalidArgumentException("Module registry: \"{$module['name']}\" missing list \"{$listKey}\".");
                }

                foreach ($module[$listKey] as $value) {
                    if (! is_string($value) || $value === '') {
                        throw new InvalidArgumentException("Module registry: \"{$module['name']}.{$listKey}\" must contain nonempty strings.");
                    }
                }

                if (count($module[$listKey]) !== count(array_unique($module[$listKey]))) {
                    throw new InvalidArgumentException("Module registry: \"{$module['name']}.{$listKey}\" contains duplicates.");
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
        if ($this->exactTableOwners !== null) {
            return $this->exactTableOwners[$table] ?? null;
        }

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

        if ($this->exactTableOwners === null && in_array($table, $definition['not_owned'], true)) {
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
