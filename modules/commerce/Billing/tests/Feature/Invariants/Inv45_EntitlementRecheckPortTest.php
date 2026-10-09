<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use Billing\Application\Entitlements\ResolveEntitlement;
use Billing\Contracts\EntitlementPort;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/../Grants/support.php';
require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
    test()->seed(AiAgentsSeeder::class);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 45', function (): void {
    it('detector contract: EntitlementPort is bound and answers agent enablement from rows', function (): void {
        $school = School::factory()->create();
        $account = grantsSchoolAccount(school: $school);
        grantsAgentEntitlement(account: $account, agentCode: AgentCode::HomeworkCheck->value, enabled: false);

        $enabled = app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: fn (): bool => app(EntitlementPort::class)->isAgentEnabled(
                schoolId: $school->id,
                agentCode: AgentCode::HomeworkCheck->value,
            ),
        );

        expect(app(EntitlementPort::class))->toBeInstanceOf(ResolveEntitlement::class)
            ->and($enabled)->toBeFalse()
            ->and(app(EntitlementRepository::class))->toBeInstanceOf(EntitlementRepository::class);
    });

    it('rejects disabled agent entitlement before publication can occur', function (): void {
        $school = School::factory()->create();
        $account = grantsSchoolAccount(school: $school);
        grantsAgentEntitlement(account: $account, agentCode: AgentCode::Recommendations->value, enabled: false);

        $enabled = app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: fn (): bool => app(EntitlementPort::class)->isAgentEnabled(
                schoolId: $school->id,
                agentCode: AgentCode::Recommendations->value,
            ),
        );

        expect($enabled)->toBeFalse();
    });
});
