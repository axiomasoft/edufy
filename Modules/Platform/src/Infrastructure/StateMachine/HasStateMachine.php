<?php

declare(strict_types=1);

namespace Platform\Infrastructure\StateMachine;

use LogicException;

trait HasStateMachine
{
    public static function bootHasStateMachine(): void
    {
        static::saving(function ($model): void {
            if ($model->exists && $model->isDirty('status')) {
                throw new LogicException('Статус изменяется только через именованное ребро StateMachinePort.');
            }
        });
    }
}
