<?php

declare(strict_types=1);

use Analytics\Contracts\GovernmentSchoolFacts;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

/**
 * Producer boundary: school.government_school_facts.* over the real HTTP kernel. The raw school-local counts are a
 * scripted GovernmentSchoolFacts (their SQL is unchanged); here: suppression before the wire, provenance meta,
 * stale/incomplete period and the school scope.
 */
const GOV_FACTS_BEARER = 'school-government-facts-bearer-0001';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'government', 'sha256' => hash('sha256', GOV_FACTS_BEARER), 'testing' => true,
        'operations' => ['school.government_school_facts.daily_facts', 'school.government_school_facts.academic_year_on',
            'school.government_school_facts.contingent_counts', 'school.government_school_facts.report_counts']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    CarbonImmutable::setTestNow('2026-10-12T09:00:00Z');
    $this->raw = new class implements GovernmentSchoolFacts
    {
        /** @var array<string, int> */
        public array $byClass = [];

        public function dailyFacts(string $schoolId, string $day): array
        {
            return ['attendance_rate' => '0.9100', 'avg_mark' => '4.10', 'students_active_by_class' => $this->byClass, 'classes_count' => count($this->byClass), 'staff_active_count' => 7];
        }

        public function academicYearOn(string $schoolId, string $date): ?array
        {
            return $date < '2026-09-01' ? null : ['id' => '01920000-0000-7000-8000-0000000007a1', 'name' => '2026/2027', 'starts_on' => '2026-09-01'];
        }

        public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
        {
            return ['students_total' => 2, 'students_by_grade' => ['5' => 2], 'admissions_count' => 1, 'withdrawals_count' => 0, 'graduates_count' => 0, 'staff_total' => 7];
        }

        public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
        {
            return ['certificates_issued_count' => 0, 'certificates_with_honors_count' => 0, 'staff_by_category' => ['qualification_category' => [], 'education_level' => []]];
        }
    };
    app()->instance(GovernmentSchoolFacts::class, $this->raw);
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** @param array<string, mixed> $payload */
function govFactsWire(string $op, array $payload, ?string $scopeSchool): TestResponse
{
    return test()->withToken(GOV_FACTS_BEARER)->postJson('/internal/v1/government-school-facts/'.$op, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'school', 'owner' => 'school', 'id' => $scopeSchool, 'purpose' => 'government_school_facts'],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

function analyticsRow(string $school, string $day, string $writtenAt): void
{
    app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => SchoolAnalyticsDaily::factory()->create(['school_id' => $school, 'date' => $day, 'updated_at' => $writtenAt, 'created_at' => $writtenAt]));
}

it('suppresses small classes and their rates before the facts leave the school', function (): void {
    $school = School::factory()->create()->id;
    [$small, $big] = ['01920000-0000-7000-8000-0000000007c1', '01920000-0000-7000-8000-0000000007c2'];
    $this->raw->byClass = [$small => 2, $big => 20];
    analyticsRow($school, '2026-10-10', '2026-10-11T02:00:00Z');

    $r = govFactsWire('daily-facts', ['school_id' => $school, 'day' => '2026-10-10', 'min_cell' => 5], $school);
    expect($r->status())->toBe(200, (string) $r->getContent());
    $facts = $r->json('data.result.facts');
    $meta = $r->json('data.result.meta');
    // the small class is hidden; the big one too (otherwise total − big reveals it)
    expect($facts['students_active_by_class'])->toBe([$small => null, $big => null])
        ->and($facts['students_active_count'])->toBe(22)
        ->and($facts['attendance_rate'])->toBe('0.9100')
        ->and($meta['suppression'])->toBe(['min_cell' => 5, 'cells' => ['segment:'.$small, 'segment:'.$big]])
        ->and($meta['completeness'])->toBe('partial')
        ->and($meta['school_id'])->toBe($school)
        ->and($meta['period'])->toBe(['from' => '2026-10-10', 'to' => '2026-10-10'])
        ->and($meta['form'])->toBe('daily_dashboard')
        ->and($meta['generation'])->toBe(CarbonImmutable::parse('2026-10-11T02:00:00Z')->getTimestampMs())
        ->and($meta['revision'])->toStartWith('sha256:');

    // same inputs → same revision; nothing person-level in the answer
    expect(govFactsWire('daily-facts', ['school_id' => $school, 'day' => '2026-10-10', 'min_cell' => 5], $school)->json('data.result.meta.revision'))->toBe($meta['revision'])
        ->and(json_encode($r->json('data.result')))->not->toContain('student_id')->not->toContain('name');
});

it('answers an empty cohort with zero and no rates', function (): void {
    $school = School::factory()->create()->id;
    analyticsRow($school, '2026-10-10', '2026-10-11T02:00:00Z');

    $facts = govFactsWire('daily-facts', ['school_id' => $school, 'day' => '2026-10-10', 'min_cell' => 5], $school)->json('data.result.facts');
    expect($facts['students_active_count'])->toBe(0)->and($facts['students_active_by_class'])->toBe([])
        ->and($facts['attendance_rate'])->toBeNull()->and($facts['avg_mark'])->toBeNull();
});

it('never infers complete source history from a closed date or projection timestamp', function (): void {
    $school = School::factory()->create()->id;
    $this->raw->byClass = ['01920000-0000-7000-8000-0000000007c3' => 30];
    analyticsRow($school, '2026-10-11', '2026-10-11T12:00:00Z');

    $partial = govFactsWire('daily-facts', ['school_id' => $school, 'day' => '2026-10-11', 'min_cell' => 5], $school)->json('data.result.meta');
    $missing = govFactsWire('daily-facts', ['school_id' => $school, 'day' => '2026-10-09', 'min_cell' => 5], $school)->json('data.result.meta');
    expect($partial['completeness'])->toBe('partial')->and($partial['as_of'])->toBe('2026-10-11T12:00:00.000+00:00')
        ->and($missing['completeness'])->toBe('missing')->and($missing['as_of'])->toBeNull()->and($missing['generation'])->toBe(0);

    $open = govFactsWire('contingent-counts', ['school_id' => $school, 'snapshot_date' => '2026-10-12', 'year_start' => '2026-09-01'], $school)->json('data.result');
    $closed = govFactsWire('report-counts', ['school_id' => $school, 'academic_year_id' => '01920000-0000-7000-8000-0000000007a1', 'snapshot_date' => '2026-10-11', 'year_start' => '2026-09-01'], $school)->json('data.result.meta');
    expect($open['meta']['completeness'])->toBe('partial')->and($open['meta']['form'])->toBe('contingent_counts')
        ->and($open['facts']['students_total'])->toBe(2)
        ->and($closed['completeness'])->toBe('partial')->and($closed['period'])->toBe(['from' => '2026-09-01', 'to' => '2026-10-11']);

    $noYear = govFactsWire('academic-year-on', ['school_id' => $school, 'date' => '2026-08-01'], $school)->json('data.result');
    expect($noYear['facts'])->toBeNull()->and($noYear['meta']['completeness'])->toBe('missing');
});

it('answers only for the school of the scope', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;

    expect(govFactsWire('daily-facts', ['school_id' => $other, 'day' => '2026-10-10', 'min_cell' => 5], $school)->status())->toBe(403)
        ->and(govFactsWire('daily-facts', ['school_id' => $school, 'day' => '2026-10-10', 'min_cell' => 0], $school)->status())->toBe(422);
});

it('distinguishes a recomputed generation from a changed facts revision without claiming completeness', function (): void {
    $school = School::factory()->create()->id;
    $class = '01920000-0000-7000-8000-0000000007c4';
    $this->raw->byClass = [$class => 30];
    analyticsRow($school, '2026-10-10', '2026-10-11T02:00:00Z');
    $read = fn (): array => govFactsWire('daily-facts', ['school_id' => $school, 'day' => '2026-10-10', 'min_cell' => 5], $school)
        ->assertOk()->json('data.result.meta');
    $first = $read();
    app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => SchoolAnalyticsDaily::query()
        ->where('school_id', $school)->whereDate('date', '2026-10-10')->update(['updated_at' => '2026-10-12T08:00:00Z']));
    $recomputed = $read();
    $this->raw->byClass = [$class => 31];
    $changed = $read();

    expect($recomputed['revision'])->toBe($first['revision'])
        ->and($recomputed['generation'])->toBeGreaterThan($first['generation'])
        ->and($recomputed['as_of'])->toBe('2026-10-12T08:00:00.000+00:00')
        ->and($changed['revision'])->not->toBe($first['revision'])
        ->and($changed['completeness'])->toBe('partial');
});
