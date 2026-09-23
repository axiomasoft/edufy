<?php

declare(strict_types=1);

namespace Identity\Contracts;

enum OnboardingChannel: string
{
    case SchoolAdmin = 'school_admin';
    case ParentSelfService = 'parent_self_service';
}
