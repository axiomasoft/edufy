<?php

declare(strict_types=1);

use Billing\Application\Grants\ApplyPlanChangeGrant;
use Billing\Application\Grants\ComputeGrantRemainder;
use Billing\Application\Grants\GrantsEscalationException;
use Billing\Application\Grants\ResetGrants;
use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Application\Reservations\ReserveCredits;
use Billing\Application\Reservations\SettleReservation;
use Billing\Contracts\CreditEntryType;
use Billing\Contracts\CreditLedger;
use Billing\Contracts\EntitlementPort;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Reservation;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Billing\Tests\Support\AgentCatalog;
use Billing\Tests\Support\SchoolRef;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingGrants');

beforeEach(function (): void {
    seedBillingLedger();
    AgentCatalog::bind();
});

afterEach(function (): void {
    Mockery::close();
    app(TenantContext::class)->clear();
});

describe('BillingGrants reset job', function (): void {
    it('reproduces canon variant B: grant 1000, consumed 700, balance 340 expires exactly 300', function (): void {
        $frozen = CarbonImmutable::parse('2026-10-31 11:25:17', 'UTC');
        CarbonImmutable::setTestNow($frozen);
        Carbon::setTestNow($frozen);

        try {
            $school = SchoolRef::create();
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
        } finally {
            CarbonImmutable::setTestNow();
            Carbon::setTestNow();
        }
    });

    it('expires the immediately preceding calendar grant independently of the execution day', function (
        string $clock,
        ?string $periodKey,
        string $previousPeriodKey,
        string $requestedPeriodKey,
    ): void {
        $frozen = CarbonImmutable::parse($clock, 'UTC');
        CarbonImmutable::setTestNow($frozen);
        Carbon::setTestNow($frozen);

        try {
            $school = SchoolRef::create();
            $account = grantsSchoolAccount(school: $school, balance: '0.0000');
            grantsAiCreditsEntitlement(account: $account, value: '1000.0000');
            grantsSeedCanonVariantB(account: $account, periodKey: $previousPeriodKey);

            app(ResetGrants::class)->execute(periodKey: $periodKey);

            $expiry = CreditEntry::query()
                ->where('account_id', $account->id)
                ->where('entry_type', CreditEntryType::Expiry->value)
                ->sole();
            $grant = CreditEntry::query()
                ->where('account_id', $account->id)
                ->where('entry_type', CreditEntryType::PlanGrant->value)
                ->where('period_key', $requestedPeriodKey)
                ->sole();

            expect($expiry->period_key)->toBe($previousPeriodKey)
                ->and((string) $expiry->delta)->toBe('-300.0000')
                ->and((string) $expiry->balance_after)->toBe('40.0000')
                ->and((string) $grant->delta)->toBe('1000.0000')
                ->and((string) $grant->balance_after)->toBe('1040.0000')
                ->and((string) $account->fresh()->balance)->toBe('1040.0000');
        } finally {
            CarbonImmutable::setTestNow();
            Carbon::setTestNow();
        }
    })->with([
        'explicit September on October 31' => ['2026-10-31 11:25:17', '2026-09', '2026-08', '2026-09'],
        'default October on October 31' => ['2026-10-31 11:25:17', null, '2026-09', '2026-10'],
        'non-leap February parse' => ['2026-03-29 11:25:17', '2026-02', '2026-01', '2026-02'],
        'leap February parse' => ['2028-03-30 11:25:17', '2028-02', '2028-01', '2028-02'],
        'default March after non-leap February' => ['2026-03-31 11:25:17', null, '2026-02', '2026-03'],
        'default March after leap February' => ['2028-03-31 11:25:17', null, '2028-02', '2028-03'],
        'January year boundary' => ['2026-01-31 11:25:17', '2026-01', '2025-12', '2026-01'],
        'scheduled first day' => ['2026-10-01 00:05:00', null, '2026-09', '2026-10'],
    ]);

    it('rejects a duplicate reset run via the plan_grant partial unique index', function (): void {
        $school = SchoolRef::create();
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
        $school = SchoolRef::create();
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
        $schoolWithGrant = SchoolRef::create();
        $schoolWithoutGrant = SchoolRef::create();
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
        $school = SchoolRef::create();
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
        $school = SchoolRef::create();
        $account = grantsSchoolAccount(school: $school);
        $port = app(EntitlementPort::class);

        grantsAgentEntitlement(account: $account, agentCode: 'homework_check', enabled: true);
        $enabledRow = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): bool => $port->isAgentEnabled(
            schoolId: $school->id,
            agentCode: 'homework_check',
        ));

        grantsAgentEntitlement(account: $account, agentCode: 'recommendations', enabled: false);
        $disabledRow = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): bool => $port->isAgentEnabled(
            schoolId: $school->id,
            agentCode: 'recommendations',
        ));

        $schoolDefaultTrue = SchoolRef::create();
        grantsSchoolAccount(school: $schoolDefaultTrue);
        $defaultTrue = app(TenantContext::class)->runFor(new TenantKey('school', $schoolDefaultTrue->id), fn (): bool => $port->isAgentEnabled(
            schoolId: $schoolDefaultTrue->id,
            agentCode: 'homework_check',
        ));

        $schoolDefaultFalse = SchoolRef::create();
        // AiCore's catalog default for recommendations is off (was AiAgentsSeeder); the owner double models it.
        app(AgentCatalog::class)->disable('recommendations');
        grantsSchoolAccount(school: $schoolDefaultFalse);
        $defaultFalse = app(TenantContext::class)->runFor(new TenantKey('school', $schoolDefaultFalse->id), fn (): bool => $port->isAgentEnabled(
            schoolId: $schoolDefaultFalse->id,
            agentCode: 'recommendations',
        ));

        expect($enabledRow)->toBeTrue()
            ->and($disabledRow)->toBeFalse()
            ->and($defaultTrue)->toBeTrue()
            ->and($defaultFalse)->toBeFalse();
    });
});

describe('BillingGrants events', function (): void {
    it('publishes grant applied and expired events through the outbox', function (): void {
        $frozen = CarbonImmutable::parse('2026-10-31 11:25:17', 'UTC');
        CarbonImmutable::setTestNow($frozen);
        Carbon::setTestNow($frozen);

        try {
            $school = SchoolRef::create();
            $account = grantsSchoolAccount(school: $school, balance: '0.0000');
            grantsAiCreditsEntitlement(account: $account, value: '1000.0000');
            grantsSeedCanonVariantB(account: $account, periodKey: '2026-08');

            app(ResetGrants::class)->execute(periodKey: '2026-09');

            $outbox = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn () => DB::table('carrier_outbox')
                ->whereIn('name', ['billing.grant.expired', 'billing.grant.applied'])
                ->pluck('name')
                ->all());

            expect($outbox)->toContain('billing.grant.expired')
                ->and($outbox)->toContain('billing.grant.applied');
        } finally {
            CarbonImmutable::setTestNow();
            Carbon::setTestNow();
        }
    });
});

describe('BillingGrants architecture', function (): void {
    it('keeps plan_grant writes inside the grants application layer', function (): void {
        $billingRoot = dirname(__DIR__, 3).'/src';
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

it('keeps reserved prior grant funded while monthly reset expires only available funds', function (): void {
    $frozen = CarbonImmutable::parse('2026-10-31 11:25:17', 'UTC');
    CarbonImmutable::setTestNow($frozen);
    Carbon::setTestNow($frozen);

    try {
        $school = SchoolRef::create();
        $account = grantsSchoolAccount(school: $school, balance: '0.0000');
        grantsAiCreditsEntitlement(account: $account, value: '100.0000');
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            app(CreditLedger::class)->grant($account->id, '100.0000', '2026-08');
            app(ReserveCredits::class)->reserve('ai', (string) Str::uuid7(), str_repeat('a', 64), $account->id, 900000, 'ai.run', 300);
        });
        app(ResetGrants::class)->execute(periodKey: '2026-09');
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            expect($account->fresh()->balance)->toBe('190.0000')
                ->and(CreditEntry::query()->where('account_id', $account->id)->where('entry_type', 'expiry')->sole()->delta)->toBe('-10.0000');
            $id = Reservation::query()->where('account_ref', $account->id)->sole()->id;
            app(SettleReservation::class)->capture('ai', $id, 900000);
            expect($account->fresh()->balance)->toBe('100.0000');
        });
    } finally {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
    }
});
