<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use Billing\Application\Grants\ApplyPlanChangeGrant;
use Billing\Application\Grants\ComputeGrantRemainder;
use Billing\Application\Grants\GrantsEscalationException;
use Billing\Application\Grants\ResetGrants;
use Billing\Contracts\CreditEntryType;
use Billing\Contracts\CreditLedger;
use Billing\Contracts\EntitlementPort;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingGrants');

beforeEach(function (): void {
    seedBillingLedger();
    test()->seed(AiAgentsSeeder::class);
});

afterEach(function (): void {
    Mockery::close();
    app(TenantContext::class)->clear();
});

describe('BillingGrants reset job', function (): void {
    it('reproduces canon variant B: grant 1000, consumed 700, balance 340 expires exactly 300', function (): void {
        $school = School::factory()->create();
        $account = grantsSchoolAccount(school: $school, balance: '0.0000');
        grantsAiCreditsEntitlement(account: $account, value: '1000.0000');
        grantsSeedCanonVariantB(account: $account, periodKey: '2026-08');

        app(ResetGrants::class)->execute(periodKey: '2026-09');

        $expiry = CreditEntry::query()
            ->where('account_id', $account->id)
            ->where('entry_type', CreditEntryType::Expiry->value)
            ->first();

        expect($expiry)->not->toBeNull()
            ->and((string) $expiry->delta)->toBe('-300.0000')
            ->and(CreditEntry::query()
                ->where('account_id', $account->id)
                ->where('entry_type', CreditEntryType::PlanGrant->value)
                ->where('period_key', '2026-09')
                ->count())->toBe(1);
    });

    it('rejects a duplicate reset run via the plan_grant partial unique index', function (): void {
        $school = School::factory()->create();
        $account = grantsSchoolAccount(school: $school, balance: '100.0000');
        grantsAiCreditsEntitlement(account: $account, value: '500.0000');

        app(ResetGrants::class)->execute(periodKey: '2026-09');

        expect(fn () => app(ResetGrants::class)->execute(periodKey: '2026-09'))
            ->toThrow(UniqueConstraintViolationException::class)
            ->and(CreditEntry::query()
                ->where('account_id', $account->id)
                ->where('entry_type', CreditEntryType::PlanGrant->value)
                ->where('period_key', '2026-09')
                ->count())->toBe(1);
    });

    it('skips expiry when grant rollover is full', function (): void {
        $school = School::factory()->create();
        $account = grantsSchoolAccount(school: $school, balance: '0.0000');
        grantsAiCreditsEntitlement(account: $account, value: '1000.0000');
        grantsSeedCanonVariantB(account: $account, periodKey: '2026-08');

        $realSettings = app(SettingsPort::class);
        $settings = Mockery::mock(SettingsPort::class);
        $settings->shouldReceive('resolve')->andReturnUsing(
            function (string $key, array $scopeIds = []) use ($realSettings, $school): mixed {
                if ($key === 'billing.grant_rollover' && ($scopeIds['school'] ?? null) === $school->id) {
                    return 'full';
                }

                return $realSettings->resolve($key, $scopeIds);
            },
        );
        $settings->shouldReceive('put')->andReturnUsing(fn (...$args) => $realSettings->put(...$args));
        $settings->shouldReceive('forget')->andReturnUsing(fn (...$args) => $realSettings->forget(...$args));
        $settings->shouldReceive('resolveMany')->andReturnUsing(fn (...$args) => $realSettings->resolveMany(...$args));
        $settings->shouldReceive('explain')->andReturnUsing(fn (...$args) => $realSettings->explain(...$args));
        $settings->shouldReceive('registerScope')->andReturnUsing(fn (...$args) => $realSettings->registerScope(...$args));
        $settings->shouldReceive('registerParents')->andReturnUsing(fn (...$args) => $realSettings->registerParents(...$args));
        app()->instance(SettingsPort::class, $settings);

        $reset = new ResetGrants(
            settings: $settings,
            ledger: app(CreditLedger::class),
            lock: app(AccountRowLock::class),
            remainder: app(ComputeGrantRemainder::class),
            entitlements: app(EntitlementRepository::class),
            events: app(EventBus::class),
            registry: app(EventRegistry::class),
            tenant: app(TenantContext::class),
        );
        $reset->execute(periodKey: '2026-09');

        expect(CreditEntry::query()
            ->where('account_id', $account->id)
            ->where('entry_type', CreditEntryType::Expiry->value)
            ->count())->toBe(0);
    });

    it('stops the job when purchased_expiry_months is greater than zero', function (): void {
        grantsSetPurchasedExpiryMonths(months: 1);

        expect(fn () => app(ResetGrants::class)->execute(periodKey: '2026-09'))
            ->toThrow(GrantsEscalationException::class, 'billing.purchased_expiry_months_unsupported');

        $exitCode = Artisan::call('billing:grants:reset', ['--period' => '2026-09']);
        expect($exitCode)->toBe(1);
    });

    it('detects accounts without an ai_credits entitlement row', function (): void {
        $schoolWithGrant = School::factory()->create();
        $schoolWithoutGrant = School::factory()->create();
        $withGrant = grantsSchoolAccount(school: $schoolWithGrant);
        $withoutGrant = grantsSchoolAccount(school: $schoolWithoutGrant);
        grantsAiCreditsEntitlement(account: $withGrant);

        $missing = app(ResetGrants::class)->detectAccountsWithoutGrant();

        expect($missing)->toContain($withoutGrant->id)
            ->and($missing)->not->toContain($withGrant->id);
    });
});

describe('BillingGrants plan-change', function (): void {
    it('creates a plan-change grant with a distinct period key', function (): void {
        $school = School::factory()->create();
        $account = grantsSchoolAccount(school: $school, balance: '100.0000');
        grantsAiCreditsEntitlement(account: $account, value: '1000.0000');

        app(ApplyPlanChangeGrant::class)->execute(
            accountId: $account->id,
            delta: '2000.0000',
            label: 'premium',
            periodKey: '2026-09:plan-change:premium',
        );

        app(ResetGrants::class)->execute(periodKey: '2026-09');

        expect(CreditEntry::query()
            ->where('account_id', $account->id)
            ->where('entry_type', CreditEntryType::PlanGrant->value)
            ->where('period_key', '2026-09:plan-change:premium')
            ->exists())->toBeTrue()
            ->and(CreditEntry::query()
                ->where('account_id', $account->id)
                ->where('entry_type', CreditEntryType::PlanGrant->value)
                ->where('period_key', '2026-09')
                ->exists())->toBeTrue();
    });
});

describe('BillingGrants EntitlementPort', function (): void {
    it('resolves agent entitlement from rows and defaults in four cases', function (): void {
        $school = School::factory()->create();
        $account = grantsSchoolAccount(school: $school);
        $port = app(EntitlementPort::class);

        grantsAgentEntitlement(account: $account, agentCode: AgentCode::HomeworkCheck->value, enabled: true);
        $enabledRow = app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: fn (): bool => $port->isAgentEnabled(
                schoolId: $school->id,
                agentCode: AgentCode::HomeworkCheck->value,
            ),
        );

        grantsAgentEntitlement(account: $account, agentCode: AgentCode::Recommendations->value, enabled: false);
        $disabledRow = app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: fn (): bool => $port->isAgentEnabled(
                schoolId: $school->id,
                agentCode: AgentCode::Recommendations->value,
            ),
        );

        $schoolDefaultTrue = School::factory()->create();
        grantsSchoolAccount(school: $schoolDefaultTrue);
        $defaultTrue = app(TenantContext::class)->runForSchool(
            schoolId: $schoolDefaultTrue->id,
            operation: fn (): bool => $port->isAgentEnabled(
                schoolId: $schoolDefaultTrue->id,
                agentCode: AgentCode::HomeworkCheck->value,
            ),
        );

        $schoolDefaultFalse = School::factory()->create();
        grantsSchoolAccount(school: $schoolDefaultFalse);
        $defaultFalse = app(TenantContext::class)->runForSchool(
            schoolId: $schoolDefaultFalse->id,
            operation: fn (): bool => $port->isAgentEnabled(
                schoolId: $schoolDefaultFalse->id,
                agentCode: AgentCode::Recommendations->value,
            ),
        );

        expect($enabledRow)->toBeTrue()
            ->and($disabledRow)->toBeFalse()
            ->and($defaultTrue)->toBeTrue()
            ->and($defaultFalse)->toBeFalse();
    });
});

describe('BillingGrants events', function (): void {
    it('publishes grant applied and expired events through the outbox', function (): void {
        $school = School::factory()->create();
        $account = grantsSchoolAccount(school: $school, balance: '0.0000');
        grantsAiCreditsEntitlement(account: $account, value: '1000.0000');
        grantsSeedCanonVariantB(account: $account, periodKey: '2026-08');

        app(ResetGrants::class)->execute(periodKey: '2026-09');

        $outbox = app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: fn () => DomainEventOutbox::query()
                ->whereIn('name', ['billing.grant.expired', 'billing.grant.applied'])
                ->pluck('name')
                ->all(),
        );

        expect($outbox)->toContain('billing.grant.expired')
            ->and($outbox)->toContain('billing.grant.applied');
    });
});

describe('BillingGrants architecture', function (): void {
    it('keeps plan_grant writes inside the grants application layer', function (): void {
        $billingRoot = base_path('modules/commerce/Billing/src');
        $allowed = [
            'Application/Grants/ResetGrants.php',
            'Application/Grants/ApplyPlanChangeGrant.php',
            'Application/Ledger/CreditLedgerService.php',
            'Contracts/CreditEntryType.php',
            'Infrastructure/Detectors/DuplicatePlanGrantDetector.php',
        ];

        $matches = [];
        $command = sprintf(
            "grep -R --line-number -E \"entryType: CreditEntryType::PlanGrant|entry_type.*plan_grant|'plan_grant'\" %s",
            escapeshellarg($billingRoot),
        );
        exec($command, $matches);

        foreach ($matches as $line) {
            [$path] = explode(':', $line, 2);
            $relative = str_replace($billingRoot.'/', '', $path);
            expect($allowed)->toContain($relative);
        }
    });
});
