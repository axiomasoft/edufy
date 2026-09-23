<?php

declare(strict_types=1);

it('routes TenantSqlGuard school_id probes through bounded metadata cache', function (): void {
    $guard = file_get_contents(base_path('Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php'));
    $provider = file_get_contents(base_path('Modules/Platform/src/PlatformServiceProvider.php'));

    expect($guard)->toContain('schoolColumnCache->hasSchoolColumn')
        ->and($provider)->toContain('TenantSchoolColumnMetadataCache::class')
        ->and($provider)->toContain('MigrationsEnded::class')
        ->and($provider)->toContain('TenantSqlWriteOwnerRegistry::class');
});
