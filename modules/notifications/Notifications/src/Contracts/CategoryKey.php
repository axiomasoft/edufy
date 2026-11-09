<?php

declare(strict_types=1);

namespace Notifications\Contracts;

final readonly class CategoryKey
{
    public function __construct(public string $value)
    {
        if (! preg_match('/^[a-z][a-z0-9_]{0,29}$/', $value)) {
            throw new \InvalidArgumentException('Invalid notification category key.');
        }
    }
}
