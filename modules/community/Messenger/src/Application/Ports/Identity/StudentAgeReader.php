<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/StudentAgeReader (owner: identity); owning identity protocol unavailable. */
interface StudentAgeReader
{
    public function ageBand(string $userId): AgeBand;
}
