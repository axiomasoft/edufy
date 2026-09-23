<?php

declare(strict_types=1);

namespace Clubs\Domain\Models\Concerns;

use Clubs\Application\Membership\ClubMembershipWriteGuard;
use Illuminate\Database\Eloquent\Model;

trait HasClubMembershipWritePath
{
    public static function bootHasClubMembershipWritePath(): void
    {
        static::saving(function (Model $model): void {
            app(ClubMembershipWriteGuard::class)->assertAllowed(insert: ! $model->exists);
        });

        static::deleting(function (): void {
            app(ClubMembershipWriteGuard::class)->assertAllowed(insert: false);
        });
    }
}
