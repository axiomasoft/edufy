<?php

declare(strict_types=1);

it('routes TenantSqlGuard school_id probes through bounded metadata cache', function (): void {
    // Review A F1 / owner decision R1 (2026-10-09): the generic guard is chassis (edufy/runtime) and registers in every
    // service with a schema; domain rules come only from the owners through the kernel registries.
    $guard = file_get_contents(base_path('packages/runtime/src/Database/Tenancy/TenantSqlGuard.php'));
    $provider = file_get_contents(base_path('packages/runtime/src/RuntimeServiceProvider.php'));

    expect($guard)->toContain('schoolColumnCache->hasSchoolColumn')
        ->and($guard)->not->toContain('Contingent\\')
        ->and($guard)->not->toContain('Files\\')
        ->and($guard)->not->toContain('Platform\\')
        ->and($guard)->toContain('ownerExemptions->bypassesStatement')
        ->and($guard)->toContain('ownerExemptions->bypassesPlatformRead')
        ->and($guard)->toContain('ownerExemptions->bypassesSelect')
        ->and($guard)->toContain('ownerExemptions->bypassesSchoolCarrier')
        ->and($guard)->toContain('policies->ruleFor')
        ->and($guard)->toContain('policies->allowsNullableSchoolScope')
        ->and($provider)->toContain('TenantSchoolColumnMetadataCache::class')
        ->and($provider)->toContain('MigrationsEnded::class')
        ->and($provider)->toContain('ScopeAncestrySqlGuard::class')
        ->and($provider)->toContain('StateMachineSqlGuard::class')
        ->and($provider)->toContain('TenantSqlGuard::class')
        ->and($provider)->toContain('StateMachinePort::class, NamedStateMachine::class')
        ->and($provider)->toContain('TenantSqlWriteOwnerRegistry::class')
        ->and(file_get_contents(base_path('packages/kernel/src/KernelServiceProvider.php')))->toContain('TenantSqlOwnerExemptionRegistry::class')
        ->and(file_get_contents(base_path('packages/kernel/src/KernelServiceProvider.php')))->toContain('TenantSqlCarrierPolicies::class')
        ->and(file_get_contents(base_path('packages/kernel/src/KernelServiceProvider.php')))->toContain('ScopeAncestryLeases::class')
        ->and(file_get_contents(base_path('modules/platform/Platform/src/PlatformServiceProvider.php')))->toContain('erasure:run')
        ->and(file_get_contents(base_path('modules/platform/Platform/src/PlatformServiceProvider.php')))->toContain('retention:purge');
});
