<?php

declare(strict_types=1);

namespace Social\Contracts;

final readonly class SocialPostRef
{
    public function __construct(public string $ref) {}
}
