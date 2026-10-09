<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/ScanStatus (owner: files); disposition pending:B3.1 (A2.5). */
enum ScanStatus: string
{
    case Pending = 'pending';
    case Clean = 'clean';
    case Infected = 'infected';
    case Skipped = 'skipped';
}
