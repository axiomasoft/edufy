<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Str;
use SocKit\Actors\Contracts\TenantResolver;
use SocKit\Actors\Exceptions\UnresolvedActorException;
use SocKit\Support\Data\InstallationRef;

final readonly class EdufySocKitTenantResolver implements TenantResolver
{
    public function __construct(private TenantContext $tenant) {}

    public function current(): InstallationRef
    {
        $key = $this->tenant->key();
        if ($key->type !== 'school' || ! Str::isUuid($key->id)) {
            throw new UnresolvedActorException('Social requires an active school tenant');
        }

        return new InstallationRef($key->id);
    }
}
