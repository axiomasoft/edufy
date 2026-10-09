<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $email
 * @property string $token
 * @property CarbonImmutable|null $created_at
 */
#[PersonalData(subject: 'email')]
#[Table(name: 'password_reset_tokens', key: 'email', incrementing: false, timestamps: false)]
final class PasswordResetToken extends Model
{
    protected $guarded = ['*'];
}
