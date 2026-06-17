<?php

declare(strict_types=1);

namespace App\Guards;

use AzGuard\Facades\AzGuard;
use AzGuard\Support\Panel;
use BackedEnum;
use RuntimeException;

/**
 * Хелпер для резолва прав панели app: AppGuard::permission(LessonPermission::View) → 'app.lessons.view'.
 */
final class AppGuard
{
    public const PANEL_ID = 'app';

    public static function panel(): Panel
    {
        return AzGuard::panel(self::PANEL_ID)
            ?? throw new RuntimeException('AzGuard-панель [app] не зарегистрирована.');
    }

    public static function permission(BackedEnum $permission): string
    {
        return self::panel()->resolvePermission($permission);
    }
}
