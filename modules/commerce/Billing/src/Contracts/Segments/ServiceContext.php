<?php

declare(strict_types=1);

namespace Billing\Contracts\Segments;

enum ServiceContext: string
{
    case SchoolLesson = 'school_lesson';
    case HomeHomework = 'home_homework';
    case TutorWorkspace = 'tutor_workspace';
    case PortalCommerce = 'portal_commerce';
    case PlatformAdmin = 'platform_admin';
}
