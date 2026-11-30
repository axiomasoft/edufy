<?php

declare(strict_types=1);

namespace Billing\Contracts\Segments;

enum ActorSegment: string
{
    case Ministry = 'ministry';
    case Region = 'region';
    case SchoolNetwork = 'school_network';
    case PublicSchool = 'public_school';
    case PrivateSchool = 'private_school';
    case SchoolTutor = 'school_tutor';
    case PrivateTutor = 'private_tutor';
    case Parent = 'parent';
    case Student = 'student';
    case PlatformSeller = 'platform_seller';
}
