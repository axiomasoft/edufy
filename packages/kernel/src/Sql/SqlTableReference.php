<?php

declare(strict_types=1);

namespace Edufy\Kernel\Sql;

final readonly class SqlTableReference
{
    public function __construct(
        public ?string $schema,
        public string $table,
        public string $operation,
    ) {}

    public function qualified(): string
    {
        return $this->schema !== null ? $this->schema.'.'.$this->table : $this->table;
    }
}
