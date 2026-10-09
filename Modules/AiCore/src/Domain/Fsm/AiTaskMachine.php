<?php

declare(strict_types=1);

namespace AiCore\Domain\Fsm;

use AiCore\Application\Run\AiTaskRunGuard;
use AiCore\Application\Run\AiTaskRunWriter;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class AiTaskMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'task.create',
            from: '[*]',
            to: 'queued',
            guard: fn (array $payload): bool => app(AiTaskRunGuard::class)->invokedByRunner(),
            policy: fn (?string $actorId, array $payload): bool => true,
            action: function (array $payload, ?string $actorId): string {
                /** @var array<string, mixed> $payload */
                return app(AiTaskRunWriter::class)->create(payload: $payload, actorId: $actorId);
            },
        );
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $allow = static fn (): bool => true;
        $runner = static fn (): bool => app(AiTaskRunGuard::class)->invokedByRunner();
        $action = static fn (string $edge) => static function (array $snapshot, array $payload) use ($edge): void {
            /** @var array<string, mixed> $snapshot */
            /** @var array<string, mixed> $payload */
            app(AiTaskRunWriter::class)->transitionAction(edge: $edge, snapshot: $snapshot, payload: $payload);
        };

        return [
            new NamedTransition(name: 'task.start', from: ['queued'], to: 'running', guard: $runner, policy: $allow, action: $action('task.start')),
            new NamedTransition(name: 'task.cancel', from: ['queued', 'running', 'awaiting_confirmation'], to: 'cancelled', guard: $runner, policy: $allow, action: $action('task.cancel')),
            new NamedTransition(name: 'task.await_confirmation', from: ['running'], to: 'awaiting_confirmation', guard: static function (array $snapshot) use ($runner): bool {
                /** @var array<string, mixed> $snapshot */
                return $runner() && app(AiTaskRunGuard::class)->requiresConfirmation($snapshot);
            }, policy: $allow, action: $action('task.await_confirmation')),
            new NamedTransition(name: 'task.complete', from: ['running', 'confirmed'], to: 'completed', guard: static function (array $snapshot) use ($runner): bool {
                if (! $runner()) {
                    return false;
                }
                /** @var array<string, mixed> $snapshot */
                $status = $snapshot['status'];
                $value = $status instanceof \BackedEnum ? $status->value : (is_string($status) ? $status : '');

                return $value === 'confirmed' || app(AiTaskRunGuard::class)->canAutoComplete($snapshot);
            }, policy: $allow, action: $action('task.complete')),
            new NamedTransition(name: 'task.fail', from: ['running'], to: 'failed', guard: $runner, policy: $allow, action: $action('task.fail')),
            new NamedTransition(name: 'task.timeout', from: ['running'], to: 'failed', guard: static function (array $snapshot, array $payload) use ($runner): bool {
                /** @var array<string, mixed> $snapshot */
                /** @var array<string, mixed> $payload */
                return $runner() && app(AiTaskRunGuard::class)->isTimeoutFailure($snapshot, $payload);
            }, policy: $allow, action: $action('task.timeout')),
            new NamedTransition(name: 'task.confirm', from: ['awaiting_confirmation'], to: 'confirmed', guard: $runner, policy: $allow, action: $action('task.confirm')),
            new NamedTransition(name: 'task.reject', from: ['awaiting_confirmation'], to: 'rejected', guard: $runner, policy: $allow, action: $action('task.reject')),
        ];
    }
}
