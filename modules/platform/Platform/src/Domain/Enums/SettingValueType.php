<?php

declare(strict_types=1);

namespace Platform\Domain\Enums;

/** Scalar/structured value types supported by platform settings definitions. */
enum SettingValueType: string
{
    case Bool = 'bool';
    case Int = 'int';
    case String = 'string';
    case Enum = 'enum';
    case Decimal = 'decimal';
    case Json = 'json';
}
