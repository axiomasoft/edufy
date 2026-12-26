<?php

declare(strict_types=1);

namespace Edufy\Sdk\Operations;

interface JsonSchemaValueObject
{
    /** @return array<string, mixed> */
    public static function jsonSchema(): array;
}
