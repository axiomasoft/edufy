<?php

declare(strict_types=1);

namespace Edufy\Sdk\Entity;

use InvalidArgumentException;

final readonly class EntityTypeKey
{
    private const string PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D';

    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidArgumentException(sprintf('EntityTypeKey "%s" must match <module>.<entity>.', $value));
        }
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
