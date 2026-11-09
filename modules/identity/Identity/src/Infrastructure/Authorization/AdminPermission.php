<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

enum AdminPermission: string
{
    case AccountMerge = 'account.merge';

    case SchoolCreate = 'school.create';
}
