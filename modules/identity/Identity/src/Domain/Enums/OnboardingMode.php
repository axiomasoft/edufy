<?php

declare(strict_types=1);

namespace Identity\Domain\Enums;

/** School onboarding admission mode. */
enum OnboardingMode: string
{
    case AdminOnly = 'admin_only';
    case Hybrid = 'hybrid';
    case ParentSelfService = 'parent_self_service';
}
