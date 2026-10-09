<?php

declare(strict_types=1);

namespace Moderation\Domain\Enums;

enum SanctionKind: string
{
    case Mute = 'mute';
    case PostBan = 'post_ban';
    case MessagingBan = 'messaging_ban';
    case CommunityBan = 'community_ban';
    case PlatformBan = 'platform_ban';
    case Warning = 'warning';
    case TeachingSuspension = 'teaching_suspension';
}
