<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use Edufy\Kernel\Tenancy\TenantContext as HostTenantContext;

final readonly class ChatomTenantContext implements TenantContext
{
    public function __construct(private HostTenantContext $host) {}

    public function current(): TenantKey
    {
        $key = $this->host->key();

        return TenantKey::from($key->type.':'.($key->id ?? 'installation'));
    }
}
