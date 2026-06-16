<?php

declare(strict_types=1);

namespace App\Enums\User;

enum UserRole: string
{
    case User = 'user';
    case Moderator = 'moderator';
    case Admin = 'admin';
}
