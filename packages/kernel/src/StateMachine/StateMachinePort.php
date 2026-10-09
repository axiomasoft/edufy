<?php

declare(strict_types=1);

namespace Edufy\Kernel\StateMachine;

use Closure;

interface StateMachinePort
{
    /** @param list<NamedTransition> $edges $modelClass — имя носителя владельца, не Model/Builder через порт. */
    public function register(string $subjectType, string $modelClass, array $edges, ?NamedStateCarrier $carrier = null): void;

    /** Фабрика разрешает текущие scoped зависимости при исполнении, не при boot. */
    public function registerCreation(string $subjectType, string $edge, Closure $transitionFactory): void;

    /** @param array<string, mixed> $payload @return string ID созданного носителя */
    public function create(string $edge, string $subjectType, array $payload, ?string $actorId = null): string;

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $subjectType, string $subjectId, ?string $actorId = null, array $payload = []): string;
}
