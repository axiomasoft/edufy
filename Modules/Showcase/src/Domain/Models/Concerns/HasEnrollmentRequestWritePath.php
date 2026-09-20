<?php

declare(strict_types=1);

namespace Showcase\Domain\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Showcase\Application\ShowcaseWriteGuard;

trait HasEnrollmentRequestWritePath
{
    public static function bootHasEnrollmentRequestWritePath(): void
    {
        static::saving(function (Model $model): void {
            app(ShowcaseWriteGuard::class)->assertEnrollmentRequestAllowed(insert: ! $model->exists);
        });

        static::deleting(function (): void {
            app(ShowcaseWriteGuard::class)->assertEnrollmentRequestAllowed(insert: false);
        });
    }
}
