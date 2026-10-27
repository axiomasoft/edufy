<?php

declare(strict_types=1);

use Analytics\Application\Daily\SchoolAnalyticsJob;
use Analytics\Application\Ports\Moderation\SchoolModerationAnalyticsReader;
use Analytics\Contracts\GovernmentSchoolFacts;
use Analytics\Contracts\GovernmentSchoolFactsFeed;
use Analytics\Contracts\SchoolFactsPublication;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Analytics\Infrastructure\Messaging\SchoolFactsPublisher;
use Analytics\Tests\Support\ScriptedOwnerSources;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\SchoolPolicy;

const SCHOOL_FACTS_TOKEN = 'school-facts-publication-government-001';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-12T02:00:00Z'));
    SchoolPolicy::forEverySchool(['analytics.school_daily_max_window_minutes' => 120, 'gov.aggregate_suppression_k' => 30]);
    $this->sources = ScriptedOwnerSources::bind();
    config()->set('school.wire.credentials', [[
        'caller' => 'government', 'sha256' => hash('sha256', SCHOOL_FACTS_TOKEN), 'testing' => true,
        'operations' => ['school.facts.read', 'school.government_school_facts.daily_facts',
            'school.government_school_facts.academic_year_on', 'school.government_school_facts.contingent_counts',
            'school.government_school_facts.report_counts'],
    ]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    $this->raw = new class implements GovernmentSchoolFacts
    {
        public array $byClass = ['01920000-0000-7000-8000-0000000000c1' => 2, '01920000-0000-7000-8000-0000000000c2' => 20];

        public function dailyFacts(string $schoolId, string $day): array
        {
            return ['attendance_rate' => '0.9100', 'avg_mark' => '4.10', 'students_active_by_class' => $this->byClass,
                'classes_count' => count($this->byClass), 'staff_active_count' => 7];
        }

        public function academicYearOn(string $schoolId, string $date): ?array
        {
            return $date < '2026-09-01' ? null : ['id' => '01920000-0000-7000-8000-0000000000a1', 'name' => '2026/2027', 'starts_on' => '2026-09-01'];
        }

        public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
        {
            return ['students_total' => 0, 'students_by_grade' => [], 'admissions_count' => 0,
                'withdrawals_count' => 0, 'graduates_count' => 0, 'staff_total' => 7];
        }

        public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
        {
            return ['certificates_issued_count' => 0, 'certificates_with_honors_count' => 0,
                'staff_by_category' => ['qualification_category' => [], 'education_level' => []]];
        }
    };
    app()->instance(GovernmentSchoolFacts::class, $this->raw);
});

dataset('school facts forms', [
    'daily' => ['daily_dashboard', 'daily-facts', ['day' => '2026-10-11', 'min_cell' => 5]],
    'academic year' => ['academic_year', 'academic-year-on', ['date' => '2026-10-11']],
    'contingent' => ['contingent_counts', 'contingent-counts', ['snapshot_date' => '2026-10-11', 'year_start' => '2026-09-01']],
    'report' => ['report_counts', 'report-counts', ['academic_year_id' => '01920000-0000-7000-8000-0000000000a1',
        'snapshot_date' => '2026-10-11', 'year_start' => '2026-09-01']],
]);

function schoolFactsCall(string $path, array $payload, string $school, string $type = 'school'): TestResponse
{
    return test()->withToken(SCHOOL_FACTS_TOKEN)->postJson('/internal/v1/'.$path, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(),
        'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $type, 'owner' => 'school', 'id' => $type === 'platform' ? null : $school, 'purpose' => 'school.facts.read'],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

function schoolFactsRun(): int
{
    return app(SchoolAnalyticsJob::class)->run(new DateTimeImmutable('2026-10-12T02:00:00Z'));
}

function schoolFactsFeed(string $school, string $form): array
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $form): array {
        $feed = app(GovernmentSchoolFactsFeed::class);

        return match ($form) {
            'daily_dashboard' => $feed->daily($school, '2026-10-11', 5),
            'academic_year' => $feed->academicYear($school, '2026-10-11'),
            'contingent_counts' => $feed->contingent($school, '2026-10-11', '2026-09-01'),
            'report_counts' => $feed->report($school, '01920000-0000-7000-8000-0000000000a1', '2026-10-11', '2026-09-01'),
        };
    });
}

it('serves each form through the same suppressed result as its legacy handler without publishing on reads', function (string $form, string $legacy, array $parameters): void {
    $school = School::factory()->create()->id;
    $payload = ['school_id' => $school] + $parameters;
    $old = schoolFactsCall('government-school-facts/'.$legacy, $payload, $school)->assertOk()->json('data.result');
    $response = schoolFactsCall('facts/read', ['form' => $form] + $payload, $school)->assertOk();
    expect($response->json('data.result'))->toBe($old)
        ->and($response->json('data.result.meta.form'))->toBe($form)
        ->and(DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->count())->toBe(0);
})->with('school facts forms');

it('keeps a missing academic year and empty maps in their existing wire shapes', function (): void {
    $school = School::factory()->create()->id;
    $this->raw->byClass = [];
    $missing = schoolFactsCall('facts/read', ['form' => 'academic_year', 'school_id' => $school, 'date' => '2026-08-01'], $school)->assertOk();
    expect($missing->json('data.result.facts'))->toBeNull()
        ->and($missing->json('data.result.meta.completeness'))->toBe('missing');
    $empty = schoolFactsCall('facts/read', ['form' => 'daily_dashboard', 'school_id' => $school, 'day' => '2026-10-11', 'min_cell' => 5], $school)->assertOk();
    $json = json_decode($empty->getContent());
    expect($json->data->result->facts->students_active_by_class)->toBeInstanceOf(stdClass::class)
        ->and($empty->json('data.result.facts.students_active_count'))->toBe(0)
        ->and($empty->json('data.result.facts.attendance_rate'))->toBeNull();
});

it('denies mismatched and platform scopes before returning school facts', function (string $type): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    schoolFactsCall('facts/read', ['form' => 'daily_dashboard', 'school_id' => $other, 'day' => '2026-10-11', 'min_cell' => 5], $school, $type)->assertForbidden();
})->with(['school', 'platform']);

it('rejects unknown forms, mixed form arguments, invalid thresholds and undeclared personal fields', function (array $change): void {
    $school = School::factory()->create()->id;
    $payload = array_replace(['form' => 'daily_dashboard', 'school_id' => $school, 'day' => '2026-10-11', 'min_cell' => 5], $change);
    schoolFactsCall('facts/read', $payload, $school)->assertStatus(422);
})->with([
    'unknown form' => [['form' => 'unknown']],
    'wrong arguments' => [['form' => 'academic_year']],
    'invalid suppression' => [['min_cell' => 0]],
    'personal field' => [['student_id' => '01920000-0000-7000-8000-0000000000b1']],
]);

it('requires an authenticated caller authorized for the new operation', function (): void {
    $school = School::factory()->create()->id;
    config()->set('school.wire.credentials.0.operations', ['school.government_school_facts.daily_facts']);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    schoolFactsCall('facts/read', ['form' => 'daily_dashboard', 'school_id' => $school, 'day' => '2026-10-11', 'min_cell' => 5], $school)->assertForbidden();
});

it('appends each event variant with the school origin and validates its oneOf contract', function (string $form): void {
    $school = School::factory()->create()->id;
    $result = schoolFactsFeed($school, $form);
    app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => DB::transaction(fn () => app(SchoolFactsPublication::class)->publish($result)));
    $row = DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->sole();
    $payload = json_decode($row->payload);
    expect($row->origin_scope_type)->toBe('school')->and($row->origin_scope_id)->toBe($school)
        ->and($payload->meta->form)->toBe($form)->and($payload->meta->school_id)->toBe($school)
        ->and($payload->meta->revision)->toBe($result['meta']['revision']);
    $event = ['event_id' => $row->id, 'name' => $row->name, 'version' => 1, 'producer' => 'school',
        'occurred_at' => CarbonImmutable::parse($row->occurred_at)->toRfc3339String(), 'correlation_id' => null, 'causation_id' => null,
        'scope' => ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => $row->name],
        'aggregate_id' => null, 'revision' => null, 'payload' => $payload];
    $validator = app(ContractCatalog::class)->validator();
    $schema = SchemaValidator::BASE.'school/events/analytics.school_facts.published/v1.schema.json';
    expect($validator->validate($event, $schema))->toBe([]);
    // The fact fields alone cannot authorize a different discriminator, nor an extra person-level field.
    $event['payload'] = json_decode(json_encode($payload));
    $event['payload']->meta->form = 'unknown';
    expect($validator->validate($event, $schema))->not->toBe([]);
    $event['payload'] = json_decode(json_encode($payload));
    $event['payload']->facts ??= new stdClass;
    $event['payload']->facts->student_id = (string) Str::uuid7();
    expect($validator->validate($event, $schema))->not->toBe([]);
})->with(['daily_dashboard', 'academic_year', 'contingent_counts', 'report_counts']);

it('rejects a mismatched event form before appending anything', function (): void {
    $school = School::factory()->create()->id;
    $result = schoolFactsFeed($school, 'daily_dashboard');
    $result['meta']['form'] = 'report_counts';
    expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => DB::transaction(fn () => app(SchoolFactsPublication::class)->publish($result))))
        ->toThrow(LogicException::class, 'event contract');
    expect(DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->count())->toBe(0);
});

it('rejects publication from another school and from platform context', function (bool $platform): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    $result = schoolFactsFeed($school, 'daily_dashboard');
    $key = $platform ? TenantKey::platform() : new TenantKey('school', $other);
    expect(fn () => app(TenantContext::class)->runFor($key, fn () => DB::transaction(fn () => app(SchoolFactsPublication::class)->publish($result))))->toThrow(LogicException::class);
    expect(DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->count())->toBe(0);
})->with([false, true]);

it('refuses a publication outside the caller transaction', function (): void {
    $school = School::factory()->create()->id;
    $result = schoolFactsFeed($school, 'daily_dashboard');
    $original = DB::getDefaultConnection();
    config()->set('database.connections.school_facts_no_transaction', config('database.connections.'.$original));
    DB::setDefaultConnection('school_facts_no_transaction');
    try {
        expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(SchoolFactsPublication::class)->publish($result)))
            ->toThrow(LogicException::class, 'projection transaction');
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('school_facts_no_transaction');
    }
});

it('publishes suppressed facts once per changed daily row and preserves revisions on recomputation', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    expect(schoolFactsRun())->toBe(2)->and(schoolFactsRun())->toBe(0);
    $rows = DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->get();
    expect($rows)->toHaveCount(2)->and($rows->pluck('origin_scope_id')->sort()->values()->all())->toBe(collect([$school, $other])->sort()->values()->all());
    $first = json_decode($rows->firstWhere('origin_scope_id', $school)->payload, true);
    expect($first['facts']['students_active_count'])->toBeNull()->and($first['facts']['attendance_rate'])->toBeNull()
        ->and(array_values($first['facts']['students_active_by_class']))->toBe([null, null])
        ->and($first['meta']['suppression']['min_cell'])->toBe(30)
        ->and($first['meta']['completeness'])->toBe('partial');
    $this->travel(1)->minutes();
    $this->sources->openReports = 1;
    expect(schoolFactsRun())->toBe(2)->and(DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->count())->toBe(4);
    $latest = json_decode(DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->where('origin_scope_id', $school)->orderByDesc('occurred_at')->first()->payload, true);
    expect($latest['meta']['revision'])->toBe($first['meta']['revision'])
        ->and($latest['meta']['generation'])->toBeGreaterThan($first['meta']['generation']);
});

it('rolls back both the projection and an appended publication when publication fails', function (): void {
    $school = School::factory()->create()->id;
    $publisher = app(SchoolFactsPublication::class);
    app()->instance(SchoolFactsPublication::class, new class($publisher) implements SchoolFactsPublication
    {
        public function __construct(private SchoolFactsPublication $publisher) {}

        public function publish(array $result): void
        {
            $this->publisher->publish($result);
            throw new RuntimeException('publication failed after append');
        }
    });
    expect(fn () => schoolFactsRun())->toThrow(RuntimeException::class, 'publication failed after append');
    expect(app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => SchoolAnalyticsDaily::query()->count()))->toBe(0)
        ->and(DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->count())->toBe(0);
});

it('resolves owner sources before starting the local projection transaction', function (): void {
    School::factory()->create();
    $baseline = DB::connection()->transactionLevel();
    $source = Mockery::mock(SchoolModerationAnalyticsReader::class);
    $source->shouldReceive('openReportCount')->once()->andReturnUsing(function () use ($baseline): int {
        expect(DB::connection()->transactionLevel())->toBe($baseline);

        return 0;
    });
    app()->instance(SchoolModerationAnalyticsReader::class, $source);
    expect(schoolFactsRun())->toBe(1);
});
