<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface StateMachinePort
{
    /** @param list<NamedTransition> $edges $modelClass — имя носителя владельца, не Model/Builder через порт. */
    public function register(string $subjectType, string $modelClass, array $edges): void;

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $subjectType, string $subjectId, ?string $actorId = null, array $payload = []): string;
}
