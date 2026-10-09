<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Contingent\Infrastructure\Enrollment\EnrollmentWriteGuard;
use Illuminate\Database\Eloquent\Model;

trait HasEnrollmentWritePath
{
    public static function bootHasEnrollmentWritePath(): void
    {
        static::saving(function (Model $model): void {
            (new EnrollmentWriteGuard)->assertAllowed(insert: ! $model->exists);
        });
        static::deleting(function (): void {
            (new EnrollmentWriteGuard)->assertAllowed(insert: false);
        });
    }
}
