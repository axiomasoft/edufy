<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Messenger\Infrastructure\Chatom\SchoolMessengerPanel;
use Messenger\Presentation\Http\Middleware\BlockPackageRoutes;

$memberSendGrants = [
    'send_message',
    'edit_own_message',
    'delete_own_message',
    'add_reaction',
    'interact_with_extension',
];

$moderatorGrants = [
    'send_message',
    'edit_own_message',
    'delete_own_message',
    'delete_any_message',
    'remove_members',
    'pin_message',
    'mute_members',
    'add_reaction',
    'interact_with_extension',
];

$ownerGrants = [
    'send_message',
    'edit_own_message',
    'delete_own_message',
    'delete_any_message',
    'add_members',
    'remove_members',
    'update_channel',
    'pin_message',
    'mute_members',
    'add_reaction',
    'interact_with_extension',
];

return [

    'user' => [
        'model' => User::class,
    ],

    'panels' => [
        SchoolMessengerPanel::class,
    ],

    'route' => [
        'prefix' => env('CHATOM_ROUTE_PREFIX', 'api/v1/chatom'),
        'middleware' => ['api', BlockPackageRoutes::class],
    ],

    'channel_types' => [
        'direct' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => false,
            'attachments' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => $ownerGrants,
                'moderator' => $moderatorGrants,
                'member' => $memberSendGrants,
                'guest' => [],
            ],
        ],
        'edufy_group' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => false,
            'attachments' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => $ownerGrants,
                'moderator' => array_merge($moderatorGrants, ['add_members']),
                'member' => $memberSendGrants,
                'guest' => [],
            ],
        ],
        'edufy_announcement' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => false,
            'attachments' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => $ownerGrants,
                'moderator' => array_merge($moderatorGrants, ['add_members']),
                'member' => [
                    'add_reaction',
                    'interact_with_extension',
                ],
                'guest' => [
                    'add_reaction',
                    'interact_with_extension',
                ],
            ],
        ],
    ],

];
