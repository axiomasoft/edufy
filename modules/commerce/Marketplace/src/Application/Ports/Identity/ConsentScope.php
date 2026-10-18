<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentScope (owner: identity); owner protocol integration pending. */
enum ConsentScope: string
{
    case Platform = 'platform';
    case School = 'school';
}
