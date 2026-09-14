<?php

declare(strict_types=1);

namespace Platform\Infrastructure\StateMachine;

use Illuminate\Database\Eloquent\Model;
use LogicException;

trait HasStateMachine
{
    public static function bootHasStateMachine(): void
    {
        static::saving(function (Model $model): void {
            if ($model->exists && $model->isDirty(app(StateMachineRegistry::class)->fields($model->getTable()))) {
                throw new LogicException('Статус изменяется только через именованное ребро StateMachinePort.');
            }
        });
    }
}
