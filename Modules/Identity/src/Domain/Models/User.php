<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use AzGuard\Concerns\HasPermissions;
use Carbon\CarbonImmutable;
use Identity\Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Platform\Contracts\PersonalData;

/** @property CarbonImmutable|null $deleted_at */
#[PersonalData(subject: 'id')]
#[Table(name: 'users')]
final class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasPermissions, HasUuids, SoftDeletes;

    protected $guarded = ['deleted_at'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['deleted_at' => 'immutable_datetime', 'birth_date' => 'date', 'email_verified_at' => 'immutable_datetime', 'is_platform_admin' => 'boolean'];
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }
}
