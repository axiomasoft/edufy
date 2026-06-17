<?php

declare(strict_types=1);

namespace App\Enums\Tutoring;

/**
 * Статус репетиторской регистрации семьи.
 */
enum RegistrationStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case Cancelled = 'cancelled';
}
