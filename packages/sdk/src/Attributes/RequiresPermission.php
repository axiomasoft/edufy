<?php

declare(strict_types=1);

namespace Edufy\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class RequiresPermission
{
    public function __construct(public string $permission)
    {
        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/D', $permission) !== 1) {
            throw new InvalidArgumentException(sprintf('Permission "%s" must be lowercase dotted snake_case.', $permission));
        }
    }
}
