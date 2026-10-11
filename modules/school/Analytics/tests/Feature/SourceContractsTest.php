<?php

declare(strict_types=1);

use Analytics\Application\Daily\SchoolAnalyticsJob;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use Analytics\Application\Sources\BillingSource;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class)->group('Analytics');

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-18 02:00:00 UTC'));
    $this->seed([SetScopeLevelsSeeder::class]);
    SetDefinition::query()->firstOrCreate(['key' => 'analytics.school_daily_max_window_minutes'], [
        'category' => 'platform',
        'value_type' => 'int',
        'default_value' => 120,
        'constraints' => ['min' => 1, 'max' => 720],
        'scope_levels' => ['platform'],
        'description' => 'Fixture P10.7',
        'is_active' => true,
    ]);
});

it('derives ai_credits_burn_rate_pct via CreditLedgerQuery without direct bil access in Analytics', function (): void {
    require_once dirname(__DIR__, 5).'/modules/commerce/Billing/tests/Feature/Ledger/support.php';
    seedBillingLedger();

    $queried = false;
    $ledger = Mockery::mock(CreditLedgerQuery::class);
    $ledger->shouldReceive('entriesFor')->once()->andReturnUsing(function () use (&$queried): Collection {
        $queried = true;

        return new Collection;
    });
    app()->instance(CreditLedgerQuery::class, $ledger);

    $account = ledgerAccount();
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        app(SchoolAnalyticsJob::class)->run(runAt: new DateTimeImmutable('2026-09-18 02:00:00 UTC'));
    });

    expect($queried)->toBeTrue()
        ->and($account)->not->toBeNull();
    Mockery::close();
});

it('forbids foreign table references outside Application/Sources', function (): void {
    $root = base_path('modules/school/Analytics/src');
    $forbidden = shell_exec("grep -rn \"jrn_marks\\|jrn_attendance\\|bil_\\|mod_reports\\|pub_enrollment_requests\" {$root} --include='*.php' | grep -v Application/Sources/ | wc -l");

    expect(trim((string) $forbidden))->toBe('0');
});

it('exposes analytics:school-daily alongside explicit backfill command', function (): void {
    $commands = array_keys(Artisan::all());

    expect($commands)->toContain('analytics:school-daily', 'analytics:school-daily-backfill');
});

it('routes billing burn rate only through BillingSource adapter', function (): void {
    $source = app(BillingSource::class);
    expect($source->burnRatePercent(
        schoolId: (string) School::factory()->create()->id,
        date: new DateTimeImmutable('2026-09-17'),
    ))->toBeNull();
});
