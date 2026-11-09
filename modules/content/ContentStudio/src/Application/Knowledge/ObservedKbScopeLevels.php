<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use ContentStudio\Application\Ports\Platform\ScopeLevelDescriptor;
use ContentStudio\Application\Ports\Platform\ScopeLevelRegistry;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;

/** Local snapshot after audience IO; resolution performs no further owner calls. */
final readonly class ObservedKbScopeLevels implements ScopeLevelRegistry
{
    /** @param list<ScopeLevelDescriptor> $levels */
    public function __construct(private array $levels) {}

    public function activeLevelsFor(string $resolver): array
    {
        if ($resolver !== 'kb') {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $this->levels;
    }
}
