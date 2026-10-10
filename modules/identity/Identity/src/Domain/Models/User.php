<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Identity\Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * @property string|null $merged_into_id
 * @property CarbonImmutable|null $merged_at
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string|null $avatar_url
 * @property CarbonImmutable|null $birth_date
 * @property string|null $phone
 * @property bool $is_platform_admin
 * @property CarbonImmutable|null $blocked_at
 * @property int $principal_revision
 * @property string $locale
 * @property CarbonImmutable|null $email_verified_at
 * @property string $password
 * @property string|null $remember_token
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 */
#[PersonalData(subject: 'id')]
#[Table(name: 'users')]
final class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected $guarded = ['deleted_at', 'merged_into_id', 'merged_at', 'blocked_at', 'principal_revision'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'merged_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'birth_date' => 'date',
            'email_verified_at' => 'immutable_datetime',
            'is_platform_admin' => 'boolean',
            'blocked_at' => 'immutable_datetime',
            'principal_revision' => 'integer',
        ];
    }

    /** AzGuard type alias: a class name is not a valid subject type. */
    public function getMorphClass(): string
    {
        return 'identity_user';
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }
}
