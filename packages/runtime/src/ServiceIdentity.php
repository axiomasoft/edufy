<?php

declare(strict_types=1);

namespace Edufy\Runtime;

use InvalidArgumentException;

/** Identity of the service an application was built for (service.json "id"). */
final readonly class ServiceIdentity
{
    public function __construct(public string $id)
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $id) !== 1) {
            throw new InvalidArgumentException("Invalid service id '{$id}': expected ^[a-z][a-z0-9_]{0,31}$.");
        }
    }
}
