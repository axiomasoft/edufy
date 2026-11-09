<?php

declare(strict_types=1);

namespace Analytics\Contracts;

interface SchoolFactsPublication
{
    /** @param array{facts: mixed, meta: array<string, mixed>} $result */
    public function publish(array $result): void;
}
