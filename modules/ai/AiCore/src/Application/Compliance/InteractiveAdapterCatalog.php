<?php

declare(strict_types=1);

namespace AiCore\Application\Compliance;

use AiCore\Domain\Compliance\Enums\InteractiveResidency;

final readonly class InteractiveAdapterCatalog
{
    public function find(string $adapterName): ?InteractiveAdapterDescriptor
    {
        $configured = config(key: 'aicore.interactive_adapters');
        if (! is_array($configured) || ! isset($configured[$adapterName]) || ! is_array($configured[$adapterName])) {
            return null;
        }

        $row = $configured[$adapterName];
        $residency = InteractiveResidency::tryFrom(is_string($row['residency'] ?? null) ? $row['residency'] : '');
        $kinds = array_values(array_filter(
            is_array($row['kinds'] ?? null) ? $row['kinds'] : [],
            static fn (mixed $kind): bool => is_string($kind) && $kind !== '',
        ));

        if ($residency === null || $kinds === []) {
            return null;
        }

        return new InteractiveAdapterDescriptor(name: $adapterName, residency: $residency, kinds: $kinds);
    }
}
