<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Messenger\Contracts\ChannelKind;

/**
 * Maps host {@see ChannelKind} to Chatom panel channel type keys (config/chatom.php).
 */
final class HostChatomChannelTypeMapper
{
    public static function chatomTypeFor(ChannelKind $kind): string
    {
        return match ($kind) {
            ChannelKind::Direct => 'direct',
            ChannelKind::ClassChannel, ChannelKind::Announcement => 'edufy_announcement',
            ChannelKind::Subject,
            ChannelKind::Group,
            ChannelKind::Club,
            ChannelKind::ParentChat => 'edufy_group',
        };
    }
}
