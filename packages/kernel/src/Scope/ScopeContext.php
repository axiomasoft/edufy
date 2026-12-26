<?php

declare(strict_types=1);

namespace Edufy\Kernel\Scope;

final readonly class ScopeContext
{
    /** @param list<string> $visibleScopeIds */
    public function __construct(
        public string $scopeType,
        public ?string $scopeId,
        public ScopeMode $mode,
        public array $visibleScopeIds = [],
        public ?string $actorId = null,
        public ?string $activeRole = null,
    ) {}
}
