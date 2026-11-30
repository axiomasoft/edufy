<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tenancy;

final readonly class EdufyHierarchy
{
    /** @param array<string, string> $refs */
    public function __construct(
        public array $refs = [],
    ) {}

    public function get(string $wireKey): ?string
    {
        return $this->refs[$wireKey] ?? null;
    }

    /** @return array<string, string> */
    public function toWireArray(): array
    {
        return $this->refs;
    }

    public function equals(?self $other): bool
    {
        return $other !== null && $this->refs === $other->refs;
    }
}
