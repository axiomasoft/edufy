<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use SocKit\Surfaces\Data\SurfaceKindId;

final class EdufySurfaceKindMap
{
    /** @var array<string, string> */
    public const array TO_PRIVACY_FLOOR = [
        'edufy.class-community' => 'class_community',
        'edufy.school-community' => 'school_community',
        'edufy.club' => 'club',
        'edufy.subject' => 'subject',
        'edufy.school-public' => 'school_public',
        'edufy.platform-announcements' => 'platform_announcements',
        'edufy.tenant-default' => 'tenant_default',
    ];

    public static function privacyFloorKey(SurfaceKindId $kind): ?string
    {
        return self::TO_PRIVACY_FLOOR[$kind->value] ?? null;
    }
}
