<?php

declare(strict_types=1);

namespace AiCore\Domain\Models\Concerns;

use AiCore\Infrastructure\Persistence\AiTaskWriteGuard;
use Illuminate\Database\Eloquent\Model;

trait HasAiTaskWritePath
{
    public static function bootHasAiTaskWritePath(): void
    {
        static::saving(function (Model $model): void {
            app(AiTaskWriteGuard::class)->assertAllowed(insert: ! $model->exists);
        });

        static::deleting(function (): void {
            app(AiTaskWriteGuard::class)->assertAllowed(insert: false);
        });
    }
}
