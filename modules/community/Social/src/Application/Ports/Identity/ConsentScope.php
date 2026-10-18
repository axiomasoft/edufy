<?php

declare(strict_types=1);

namespace Social\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentScope (owner: identity); owning identity protocol unavailable. */
enum ConsentScope: string
{
    case Platform = 'platform';
    case School = 'school';
}
