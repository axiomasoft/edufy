<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Settings;

use Platform\Contracts\ScopeLevelDescriptor;
use Platform\Contracts\ScopeLevelRegistry;
use Platform\Domain\Models\SetScopeLevel;

final class EloquentScopeLevelRegistry implements ScopeLevelRegistry
{
    /** @return list<ScopeLevelDescriptor> */
    public function activeLevelsFor(string $resolver): array
    {
        return array_values(
            SetScopeLevel::query()
                ->where('is_active', true)
                ->whereJsonContains('resolvers', $resolver)
                ->orderBy('precedence')
                ->get()
                ->map(fn (SetScopeLevel $level): ScopeLevelDescriptor => new ScopeLevelDescriptor(
                    key: $level->key,
                    precedence: $level->precedence,
                    carrierTable: $level->carrier_table,
                ))
                ->all(),
        );
    }
}
