<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;

/** Owner-local scoped boolean; never returns another school's data or bypasses Eloquent tenancy. */
final readonly class ModuleReadAuthority
{
    public function __construct(private TenantContext $tenant) {}

    public function allows(string $moduleId, ?string $acceptedId = null): bool
    {
        ServiceCatalog::requireCapability('content.infrastructure.content.publishedmoduleeloquentreader.isPublished', 'content');

        return DB::selectOne('SELECT cnt_module_publication_current(?::uuid, ?::uuid, ?::uuid) AS allowed',
            [$moduleId, $this->tenant->key()->storedId(), $acceptedId])->allowed;
    }
}
