<?php

declare(strict_types=1);

namespace Edufy\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeWire
{
    /** @param list<string> $allowedCallers */
    public function __construct(
        public string $path,
        public array $allowedCallers,
        public int $minCallerBudgetMs = 201,
        public int $minReceiverBudgetMs = 151,
    ) {
        if (! str_starts_with($path, '/internal/v1/')) {
            throw new InvalidArgumentException(sprintf('ExposeWire path "%s" must start with "/internal/v1/".', $path));
        }
        if ($allowedCallers === []) {
            throw new InvalidArgumentException('ExposeWire must declare at least one allowed caller service.');
        }
        foreach ($allowedCallers as $caller) {
            if (preg_match('/^[a-z][a-z0-9-]{1,31}$/D', $caller) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid Wire caller service id "%s".', $caller));
            }
        }
        if ($minReceiverBudgetMs < 151 || $minCallerBudgetMs < $minReceiverBudgetMs + 50) {
            throw new InvalidArgumentException('ExposeWire deadlines must reserve at least 50ms caller margin and 151ms receiver floor.');
        }
    }
}
