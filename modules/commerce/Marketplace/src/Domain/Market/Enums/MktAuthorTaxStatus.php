<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Enums;

enum MktAuthorTaxStatus: string
{
    case Npd = 'npd';
    case Ip = 'ip';
    case Other = 'other';
}
