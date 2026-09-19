<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

final readonly class KbContext
{
    /**
     * @param  array<string, string|null>  $scopeIds
     */
    public function __construct(
        public array $scopeIds = [],
        public ?int $studentAge = null,
    ) {}
}
