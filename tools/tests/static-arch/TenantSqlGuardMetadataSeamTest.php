<?php

declare(strict_types=1);

it('routes TenantSqlGuard school_id probes through bounded metadata cache', function (): void {
    $guard = file_get_contents(base_path('modules/platform/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php'));
    $provider = file_get_contents(base_path('modules/platform/Platform/src/PlatformServiceProvider.php'));

    expect($guard)->toContain('schoolColumnCache->hasSchoolColumn')
        ->and($guard)->not->toContain('Contingent\\')
        ->and($guard)->not->toContain('Files\\')
        ->and($provider)->toContain('TenantSchoolColumnMetadataCache::class')
        ->and($provider)->toContain('MigrationsEnded::class')
        // A2.1 moved the owner-exemption registry singleton into the chassis (packages/kernel KernelServiceProvider)
        ->and(file_get_contents(base_path('packages/kernel/src/KernelServiceProvider.php')))->toContain('TenantSqlOwnerExemptionRegistry::class')
        ->and($provider)->toContain('erasure:run')
        ->and($provider)->toContain('retention:purge')
        ->and($provider)->toContain('TenantSqlWriteOwnerRegistry::class');
});
