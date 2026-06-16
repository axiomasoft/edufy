<?php

declare(strict_types=1);

namespace App\Models\User;

use App\Enums\User\UserRole;
use Database\Factories\User\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Revoltify\Subscriptionify\Concerns\InteractsWithSubscriptions;
use Revoltify\Subscriptionify\Contracts\Subscribable;

/**
 * Application user: account, role (user/moderator/admin), locale.
 * Subscribable — carries the subscription and plan feature quotas (subscriptionify).
 */
#[Table(name: 'users')]
#[Fillable(['name', 'email', 'password', 'role', 'locale', 'avatar_url'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements Subscribable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasUuids;
    use InteractsWithSubscriptions;
    use Notifiable;
    use SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
        ];
    }
}
