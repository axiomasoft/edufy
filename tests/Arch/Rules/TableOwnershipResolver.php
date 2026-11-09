<?php

declare(strict_types=1);

namespace Tests\Arch\Rules;

use Platform\Application\Registry\ModuleRegistryReader;

final class TableOwnershipResolver
{
    public function __construct(private ModuleRegistryReader $registry) {}

    public static function forProjectMap(): self
    {
        return new self(ModuleRegistryReader::fromProjectMap());
    }

    public function ownerOfTable(string $table): ?string
    {
        return $this->registry->ownerOfTable(SqlTableReference::normalize($table));
    }

    public function tableAccessViolation(string $module, string $table): ?string
    {
        return $this->registry->tableAccessViolation($module, SqlTableReference::normalize($table));
    }
}
