<?php

declare(strict_types=1);

namespace Platform\Contracts;

use Closure;
use InvalidArgumentException;

final readonly class NamedTransition
{
    /** @param list<string> $from Guard: (snapshot, payload); Policy: (actorId, snapshot); Action: (snapshot, payload). */
    public function __construct(
        public string $name,
        public array $from,
        public string $to,
        public Closure $guard,
        public Closure $policy,
        public Closure $action,
    ) {
        if (! preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D', $name) || $from === [] || $to === '') {
            throw new InvalidArgumentException('Переход требует именованного ребра <process>.<verb> и топологии.');
        }
    }
}
