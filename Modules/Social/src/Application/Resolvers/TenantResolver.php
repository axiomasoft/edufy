<?php

declare(strict_types=1);

namespace Social\Application\Resolvers;

use LogicException;

final readonly class TenantResolver
{
    public function resolve(): string
    {
        $tenantId = config(key: 'social.tenant_id');

        if (! is_string($tenantId) || $tenantId === '') {
            throw new LogicException('Social tenant id is not configured.');
        }

        return $tenantId;
    }
}
