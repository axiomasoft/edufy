<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Lifecycle\PersonalData;

/**
 * @property string $id
 * @property string|null $user_id
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string $payload
 * @property int $last_activity
 */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'sessions', key: 'id', incrementing: false, timestamps: false)]
final class AuthSession extends Model
{
    protected $guarded = ['*'];
}
