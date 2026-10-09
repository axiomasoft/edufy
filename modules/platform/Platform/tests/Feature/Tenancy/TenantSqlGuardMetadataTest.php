<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Edufy\Runtime\Database\Tenancy\TenantSchoolColumnMetadataCache;
use Edufy\Runtime\Database\Tenancy\TenantSqlGuard;
use Edufy\Runtime\StateMachine\NamedStateMachine;
use Platform\Infrastructure\Audit\AuditRepository;
use Platform\Infrastructure\Tenancy\PlatformTenantSqlCarrierRule;

/*
 * Review A F1 / owner decision R1 (2026-10-09): the generic guard and its metadata cache are chassis and are tested in
 * packages/runtime/tests-pgsql/TenantSqlGuardMetadataTest.php (the generic assertions of this legacy file, on the
 * package's own carriers). What stays here is what Platform owns: its write owner and its carrier rules, read by the
 * runtime guard of apps/platform.
 */

it('runs the chassis guard and metadata cache in the platform service', function (): void {
    expect(app(TenantSqlGuard::class))->toBeInstanceOf(TenantSqlGuard::class)
        ->and(app(TenantSchoolColumnMetadataCache::class))->toBe(app(TenantSchoolColumnMetadataCache::class));
});

it('registers platform write owners for audit and state machine seams', function (): void {
    $registry = app(TenantSqlWriteOwnerRegistry::class);

    expect($registry->allowsFrame(AuditRepository::class, 'write'))->toBeTrue()
        ->and($registry->allowsFrame(NamedStateMachine::class, 'writeStatus'))->toBeTrue()
        ->and($registry->allowsFrame(NamedStateMachine::class, 'writeState'))->toBeTrue()
        ->and($registry->allowsFrame('Some\\Other', 'write'))->toBeFalse();
});

it('registers the platform carrier rules for its own tables only', function (): void {
    $policies = app(TenantSqlCarrierPolicies::class);
    $rule = new PlatformTenantSqlCarrierRule;

    foreach ($rule->tables() as $table) {
        expect($policies->ruleFor($table))->toBeInstanceOf(PlatformTenantSqlCarrierRule::class);
    }
    expect($rule->tables())->not->toBeEmpty()
        ->and($policies->ruleFor('org_classes'))->toBeNull();
});
