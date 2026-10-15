<?php

declare(strict_types=1);

use Billing\Application\Entitlements\ResolveEntitlement;
use Billing\Contracts\EntitlementPort;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Billing\Tests\Support\AgentCatalog;
use Billing\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../Grants/support.php';
require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
    AgentCatalog::bind();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 45', function (): void {
    it('detector contract: EntitlementPort is bound and answers agent enablement from rows', function (): void {
        $school = SchoolRef::create();
        $account = grantsSchoolAccount(school: $school);
        grantsAgentEntitlement(account: $account, agentCode: 'homework_check', enabled: false);

        $enabled = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): bool => app(EntitlementPort::class)->isAgentEnabled(
            schoolId: $school->id,
            agentCode: 'homework_check',
        ));

        expect(app(EntitlementPort::class))->toBeInstanceOf(ResolveEntitlement::class)
            ->and($enabled)->toBeFalse()
            ->and(app(EntitlementRepository::class))->toBeInstanceOf(EntitlementRepository::class);
    });

    it('rejects disabled agent entitlement before publication can occur', function (): void {
        $school = SchoolRef::create();
        $account = grantsSchoolAccount(school: $school);
        grantsAgentEntitlement(account: $account, agentCode: 'recommendations', enabled: false);

        $enabled = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): bool => app(EntitlementPort::class)->isAgentEnabled(
            schoolId: $school->id,
            agentCode: 'recommendations',
        ));

        expect($enabled)->toBeFalse();
    });
});
