<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentScope (owner: identity); disposition pending:B2.1 (A2.4). */
enum ConsentScope: string
{
    case Platform = 'platform';
    case School = 'school';
}
