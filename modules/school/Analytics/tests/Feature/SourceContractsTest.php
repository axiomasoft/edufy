<?php

declare(strict_types=1);

use Analytics\Application\Daily\SchoolAnalyticsJob;
use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use Analytics\Application\Sources\BillingSource;
use Analytics\Tests\Support\ScriptedOwnerSources;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\SchoolPolicy;

uses(RefreshDatabase::class)->group('Analytics');

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-18 02:00:00 UTC'));
    SchoolPolicy::forEverySchool(['analytics.school_daily_max_window_minutes' => 120, 'gov.aggregate_suppression_k' => 5]);
});

it('derives ai_credits_burn_rate_pct via CreditLedgerQuery without direct bil access in Analytics', function (): void {
    // The credit account and its ledger belong to commerce; both answers are scripted here.
    School::factory()->create();
    ScriptedOwnerSources::bind();
    app()->instance(CreditAccountResolver::class, new class implements CreditAccountResolver
    {
        public function resolve(CreditGateSubject $subject): ?string
        {
            return '01920000-0000-7000-8000-00000000b001';
        }
    });

    $queried = false;
    $ledger = Mockery::mock(CreditLedgerQuery::class);
    $ledger->shouldReceive('entriesFor')->once()->andReturnUsing(function (string $accountId) use (&$queried): Collection {
        $queried = $accountId === '01920000-0000-7000-8000-00000000b001';

        return new Collection;
    });
    app()->instance(CreditLedgerQuery::class, $ledger);

    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        app(SchoolAnalyticsJob::class)->run(runAt: new DateTimeImmutable('2026-09-18 02:00:00 UTC'));
    });

    expect($queried)->toBeTrue();
    Mockery::close();
});

it('forbids foreign table references outside Application/Sources', function (): void {
    $root = dirname(base_path(), 2).'/modules/school/Analytics/src';
    $forbidden = shell_exec("grep -rn \"jrn_marks\\|jrn_attendance\\|bil_\\|mod_reports\\|pub_enrollment_requests\" {$root} --include='*.php' | grep -v Application/Sources/ | wc -l");

    expect(trim((string) $forbidden))->toBe('0');
});

it('exposes analytics:school-daily alongside explicit backfill command', function (): void {
    $commands = array_keys(Artisan::all());

    expect($commands)->toContain('analytics:school-daily', 'analytics:school-daily-backfill');
});

it('routes billing burn rate only through BillingSource adapter', function (): void {
    ScriptedOwnerSources::bind();
    $source = app(BillingSource::class);
    expect($source->burnRatePercent(
        schoolId: (string) School::factory()->create()->id,
        date: new DateTimeImmutable('2026-09-17'),
    ))->toBeNull();
});

it('fails closed on the billing burn rate while commerce is not configured', function (): void {
    $saved = ['SCHOOL_COMMERCE_URL' => getenv('SCHOOL_COMMERCE_URL'), 'SCHOOL_COMMERCE_CREDENTIAL' => getenv('SCHOOL_COMMERCE_CREDENTIAL')];
    putenv('SCHOOL_COMMERCE_URL');
    putenv('SCHOOL_COMMERCE_CREDENTIAL');
    try {
        expect(fn () => app(BillingSource::class)->burnRatePercent(
            schoolId: (string) School::factory()->create()->id,
            date: new DateTimeImmutable('2026-09-17'),
        ))->toThrow(CapabilityUnavailable::class, 'school.commerce.credit_account_resolver.resolve');
    } finally {
        foreach ($saved as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
    }
});
