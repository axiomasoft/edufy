<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;

#[PersonalData(subject: 'user_id')]
#[Table(name: 'sessions', key: 'id', incrementing: false, timestamps: false)]
final class AuthSession extends Model
{
    protected $guarded = ['*'];
}
