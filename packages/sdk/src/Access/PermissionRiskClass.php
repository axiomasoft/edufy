<?php

declare(strict_types=1);

namespace Edufy\Sdk\Access;

/** Risk classification for registered permission definitions. */
enum PermissionRiskClass: string
{
    case Standard = 'standard';
    case Elevated = 'elevated';
    case Critical = 'critical';
}
