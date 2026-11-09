<?php

declare(strict_types=1);

namespace Edufy\Kernel\StateMachine;

use Closure;
use InvalidArgumentException;

final readonly class NamedTransition
{
    /** @param list<string> $from Guard: (snapshot, payload); Policy: (actorId, snapshot, payload); Action: (snapshot, payload); after: (persisted snapshot, payload), inside the transition transaction; dynamic target: (snapshot, payload). */
    public function __construct(
        public string $name,
        public array $from,
        public string|Closure $to,
        public Closure $guard,
        public Closure $policy,
        public Closure $action,
        public ?Closure $after = null,
    ) {
        if (! preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D', $name) || $from === [] || (is_string($to) && $to === '')) {
            throw new InvalidArgumentException('Переход требует именованного ребра <process>.<verb> и топологии.');
        }
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function target(array $snapshot, array $payload): string
    {
        $target = is_string($this->to) ? $this->to : ($this->to)($snapshot, $payload);

        if (! is_string($target) || $target === '') {
            throw new InvalidArgumentException('Переход должен разрешиться в непустое целевое состояние.');
        }

        return $target;
    }
}
