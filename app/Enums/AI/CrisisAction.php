<?php

declare(strict_types=1);

namespace App\Enums\AI;

/**
 * Действие системы при детекции кризиса.
 */
enum CrisisAction: string
{
    case SessionPaused = 'session_paused';
    case SupportScreenShown = 'support_screen_shown';
    case ParentNotified = 'parent_notified';
}
