<?php

declare(strict_types=1);

namespace Social\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentScope (owner: identity); disposition pending:B2.1 (A2.5). */
enum ConsentScope: string
{
    case Platform = 'platform';
    case School = 'school';
}
