<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use AzGuard\Concerns\HasPermissions;
use Carbon\CarbonImmutable;
use Chatom\Contracts\Chatable;
use Identity\Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Platform\Contracts\PersonalData;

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
final class User extends Authenticatable implements Chatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasPermissions, HasUuids, SoftDeletes;

    protected $guarded = ['deleted_at', 'merged_into_id', 'merged_at'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['merged_at' => 'immutable_datetime', 'deleted_at' => 'immutable_datetime', 'birth_date' => 'date', 'email_verified_at' => 'immutable_datetime', 'is_platform_admin' => 'boolean'];
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        $name = $this->getAttribute(key: 'name');

        if (is_string($name) && $name !== '') {
            return $name;
        }

        $email = $this->getAttribute(key: 'email');

        return is_string($email) ? $email : (string) $this->id;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
