<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tenancy;

class EdufyHierarchyContext
{
    private ?EdufyHierarchy $current = null;

    public function set(?EdufyHierarchy $hierarchy): void
    {
        $this->current = $hierarchy;
    }

    public function currentOrNull(): ?EdufyHierarchy
    {
        return $this->current;
    }

    public function current(): EdufyHierarchy
    {
        if ($this->current === null) {
            throw new HierarchyContextMissingException('EdufyHierarchyContext is not active in the current frame.');
        }

        return $this->current;
    }

    public function get(string $wireKey): ?string
    {
        return $this->current?->get($wireKey);
    }

    /** @return array<string, string> */
    public function toWireArray(): array
    {
        return $this->current?->toWireArray() ?? [];
    }
}
