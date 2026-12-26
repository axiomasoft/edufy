<?php

declare(strict_types=1);

namespace Edufy\Sdk\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class FromRoute
{
    public function __construct(public ?string $name = null) {}
}
