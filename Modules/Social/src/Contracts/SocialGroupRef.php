<?php

declare(strict_types=1);

namespace Social\Contracts;

final readonly class SocialGroupRef
{
    public function __construct(public string $ref) {}
}
