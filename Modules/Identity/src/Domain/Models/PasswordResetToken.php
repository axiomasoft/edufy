<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;

#[PersonalData(subject: 'email')]
#[Table(name: 'password_reset_tokens', key: 'email', incrementing: false, timestamps: false)]
final class PasswordResetToken extends Model
{
    protected $guarded = ['*'];
}
