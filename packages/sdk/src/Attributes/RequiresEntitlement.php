<?php

declare(strict_types=1);

namespace Edufy\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class RequiresEntitlement
{
    public const string SLOT_PATTERN = '/^(plan|app|addon|pack):[a-z][a-z0-9_-]{1,63}$/D';

    public function __construct(public string $slot)
    {
        if (preg_match(self::SLOT_PATTERN, $slot) !== 1) {
            throw new InvalidArgumentException(sprintf('Entitlement slot "%s" must match (plan|app|addon|pack):<slug>.', $slot));
        }
    }
}
