<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Erasure;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Application\Ports\Platform\LifecycleSchoolDirectory;
use SchoolOrg\Contracts\SchoolLifecycleContexts;

final readonly class TenantLifecycleContexts implements SchoolLifecycleContexts
{
    public function __construct(private TenantContext $tenant, private LifecycleSchoolDirectory $directory) {}

    public function forEachContext(callable $operation): void
    {
        $this->tenant->runFor(TenantKey::platform(), $operation);
        foreach ($this->schoolIds() as $schoolId) {
            $this->tenant->runFor(new TenantKey('school', $schoolId), $operation);
        }
    }

    public function schoolIds(): array
    {
        /** @var list<string> $schoolIds */
        $schoolIds = $this->tenant->runFor(TenantKey::platform(), fn (): array => array_values([...$this->directory->schoolIds()]));

        return $schoolIds;
    }
}
