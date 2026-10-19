<?php

declare(strict_types=1);

return [
    'driver' => env('SOCIAL_DRIVER'),
    'tenant_id' => env('SOCIAL_TENANT_ID', 'edufy-platform'),

    'floors' => [
        'tenant_default' => [
            'allowed_scopes' => ['contour', 'group', 'direct'],
            'default_scope' => 'contour',
            'max_scope' => 'contour',
            'minor_max_scope' => 'contour',
            'minor_default_scope' => 'contour',
            'contour_levels' => ['class', 'school'],
        ],
        'class_community' => [
            'allowed_scopes' => ['contour', 'direct'],
            'default_scope' => 'contour',
            'max_scope' => 'contour',
            'minor_max_scope' => 'contour',
            'minor_default_scope' => 'contour',
            'contour_levels' => ['class'],
        ],
        'school_community' => [
            'allowed_scopes' => ['contour', 'direct'],
            'default_scope' => 'contour',
            'max_scope' => 'contour',
            'minor_max_scope' => 'contour',
            'minor_default_scope' => 'contour',
            'contour_levels' => ['school'],
        ],
        'club' => [
            'allowed_scopes' => ['group', 'direct'],
            'default_scope' => 'group',
            'max_scope' => 'group',
            'minor_max_scope' => 'group',
            'minor_default_scope' => 'group',
            'contour_levels' => [],
        ],
        'subject' => [
            'allowed_scopes' => ['group', 'direct'],
            'default_scope' => 'group',
            'max_scope' => 'group',
            'minor_max_scope' => 'group',
            'minor_default_scope' => 'group',
            'contour_levels' => [],
        ],
        'school_public' => [
            'allowed_scopes' => ['public'],
            'default_scope' => 'public',
            'max_scope' => 'public',
            'minor_max_scope' => 'direct',
            'minor_default_scope' => 'direct',
            'contour_levels' => [],
        ],
        'platform_announcements' => [
            'allowed_scopes' => ['platform', 'public'],
            'default_scope' => 'platform',
            'max_scope' => 'public',
            'minor_max_scope' => 'direct',
            'minor_default_scope' => 'direct',
            'contour_levels' => [],
        ],
    ],
];
