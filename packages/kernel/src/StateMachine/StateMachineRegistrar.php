<?php

declare(strict_types=1);

namespace Edufy\Kernel\StateMachine;

use Closure;
use Platform\Contracts\NamedStateCarrier;

/** Local registration only. Execution and authorization remain owner actions. */
interface StateMachineRegistrar
{
    public function register(string $subjectType, string $modelClass, array $edges, ?NamedStateCarrier $carrier = null): void;

    public function registerCreation(string $subjectType, string $edge, Closure $transitionFactory): void;
}
