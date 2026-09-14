<?php

declare(strict_types=1);

namespace Platform\Contracts;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class PersonalData
{
    public function __construct(public string $subject) {}
}
