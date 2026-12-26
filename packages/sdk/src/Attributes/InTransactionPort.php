<?php

declare(strict_types=1);

namespace Edufy\Sdk\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS)]
final readonly class InTransactionPort
{
    public function __construct(public string $rationale = '') {}
}
