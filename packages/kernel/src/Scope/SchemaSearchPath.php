<?php

declare(strict_types=1);

namespace Edufy\Kernel\Scope;

use InvalidArgumentException;

final readonly class SchemaSearchPath
{
    /** @var list<string> */
    public array $schemas;

    /** @param list<string> $schemas */
    public function __construct(array $schemas)
    {
        if ($schemas === []) {
            throw new InvalidArgumentException('SchemaSearchPath must contain at least one schema.');
        }
        foreach ($schemas as $schema) {
            if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $schema) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid schema identifier "%s".', $schema));
            }
        }
        $this->schemas = $schemas;
    }

    public function toSql(): string
    {
        return implode(', ', $this->schemas);
    }
}
