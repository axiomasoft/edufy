<?php

declare(strict_types=1);

namespace Marketplace\Domain\Enums;

/** Lifecycle status of an isolated school storefront portal. */
enum SchoolPortalStatus: string
{
    case Provisioning = 'provisioning';
    case Active = 'active';
    case Suspended = 'suspended';
    case Archived = 'archived';
}
