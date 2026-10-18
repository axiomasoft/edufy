<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Community;

/** Local consumer copy of Social/Contracts/SocialSurface (owner: community); owning protocol not configured. */
enum SocialSurface: string
{
    case TenantDefault = 'tenant_default';
    case ClassCommunity = 'class_community';
    case SchoolCommunity = 'school_community';
    case Club = 'club';
    case Subject = 'subject';
    case SchoolPublic = 'school_public';
    case PlatformAnnouncements = 'platform_announcements';
}
