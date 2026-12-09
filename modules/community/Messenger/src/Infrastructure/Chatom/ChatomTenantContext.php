<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Tenant\Contracts\Runtime\TenantRuntime;

final readonly class ChatomTenantContext implements TenantContext
{
    public function __construct(private TenantRuntime $runtime, private TenantContextResolver $host) {}

    public function current(): ?TenantKey
    {
        $identity = $this->runtime->current()->context?->identity;
        if ($identity !== null) {
            return TenantKey::from($identity->namespace.':'.$identity->id);
        }

        // Central Edufy storage also has school-scoped logical contexts.
        $key = $this->host->currentOrNull();

        return $key === null ? null : TenantKey::from($key->type.':'.($key->id ?? 'installation'));
    }
}
