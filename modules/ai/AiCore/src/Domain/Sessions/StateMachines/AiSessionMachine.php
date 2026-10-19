<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\StateMachines;

use AiCore\Application\Interactive\AbortSession;
use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\StartSession;
use AiCore\Domain\Sessions\SessionControl;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class AiSessionMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'session.start',
            from: '[*]',
            to: 'active',
            guard: fn (): bool => app(StartSession::class)->invokedByStart(),
            policy: static fn (): bool => true,
            action: function (array $payload, ?string $actorId): string {
                /** @var array<string, mixed> $payload */
                return app(StartSession::class)->createFromTransition(payload: $payload, actorId: $actorId);
            },
        );
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $allow = static fn (): bool => true;

        return [
            new NamedTransition(
                name: 'session.end',
                from: ['active'],
                to: 'ended',
                guard: $allow,
                policy: static fn (?string $actorId, array $snapshot): bool => SessionControl::allows($actorId, $snapshot),
                action: function (array $snapshot, array $payload): null {
                    /** @var array<string, mixed> $snapshot */
                    /** @var array<string, mixed> $payload */
                    return app(CloseSession::class)->transitionAction(snapshot: $snapshot, payload: $payload, terminalStatus: 'ended');
                },
            ),
            new NamedTransition(
                name: 'session.abort',
                from: ['active'],
                to: 'aborted',
                guard: $allow,
                policy: static fn (?string $actorId, array $snapshot): bool => SessionControl::allows($actorId, $snapshot),
                action: function (array $snapshot, array $payload): null {
                    /** @var array<string, mixed> $snapshot */
                    /** @var array<string, mixed> $payload */
                    return app(AbortSession::class)->transitionAction(snapshot: $snapshot, payload: $payload);
                },
            ),
            new NamedTransition(
                name: 'session.expire',
                from: ['active'],
                to: 'expired',
                guard: $allow,
                policy: static fn (?string $actorId): bool => $actorId === null && app()->runningInConsole(),
                action: function (array $snapshot, array $payload): null {
                    /** @var array<string, mixed> $snapshot */
                    /** @var array<string, mixed> $payload */
                    return app(CloseSession::class)->transitionAction(snapshot: $snapshot, payload: $payload, terminalStatus: 'expired');
                },
            ),
        ];
    }
}
