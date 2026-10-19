<?php

declare(strict_types=1);

namespace Edufy\Kernel\StateMachine;

use Closure;
use InvalidArgumentException;

/** Административный запрос D27: Guard(payload), Policy(actorId, payload), Action(payload, actorId): created ID. */
final readonly class NamedCreationTransition
{
    public function __construct(
        public string $name,
        public string $from,
        public string $to,
        public Closure $guard,
        public Closure $policy,
        public Closure $action,
    ) {
        if (! preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D', $name) || $from === '' || $to === '') {
            throw new InvalidArgumentException('Ребро создания требует имени <process>.<verb> и состояний запроса.');
        }
    }
}
