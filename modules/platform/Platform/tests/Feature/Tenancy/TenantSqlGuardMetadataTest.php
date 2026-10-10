<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Edufy\Outbox\OutboxWriter;
use Edufy\Outbox\OwnerAuditLog;
use Edufy\Outbox\Tenancy\OutboxTenantSqlCarrierRule;
use Edufy\Runtime\Database\Tenancy\TenantSchoolColumnMetadataCache;
use Edufy\Runtime\Database\Tenancy\TenantSqlGuard;
use Edufy\Runtime\StateMachine\NamedStateMachine;
use Platform\Infrastructure\Tenancy\PlatformTenantSqlCarrierRule;

/*
 * Review A F1 / owner decision R1 (2026-10-09): the generic guard and its metadata cache are chassis and are tested in
 * packages/runtime/tests-pgsql/TenantSqlGuardMetadataTest.php (the generic assertions of this legacy file, on the
 * package's own carriers). What stays here is what Platform owns: its write owner and its carrier rules, read by the
 * runtime guard of apps/platform. B1.1: the audit/outbox carriers and their rules are owner-local chassis (edufy/outbox),
 * registered in this service like in every service with a schema.
 */

it('runs the chassis guard and metadata cache in the platform service', function (): void {
    expect(app(TenantSqlGuard::class))->toBeInstanceOf(TenantSqlGuard::class)
        ->and(app(TenantSchoolColumnMetadataCache::class))->toBe(app(TenantSchoolColumnMetadataCache::class));
});

it('registers the owner-local audit/outbox write owners and the state machine seams', function (): void {
    $registry = app(TenantSqlWriteOwnerRegistry::class);

    expect($registry->allowsFrame(OwnerAuditLog::class, 'write'))->toBeTrue()
        ->and($registry->allowsFrame(OutboxWriter::class, 'append'))->toBeTrue()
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
    expect($rule->tables())->toBe(['set_values'])
        ->and($policies->ruleFor('domain_event_outbox'))->toBeInstanceOf(OutboxTenantSqlCarrierRule::class)
        ->and($policies->ruleFor('audit_log'))->toBeInstanceOf(OutboxTenantSqlCarrierRule::class)
        ->and($policies->ruleFor('org_classes'))->toBeNull();
});
