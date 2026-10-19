<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Government\Infrastructure\Clients\School\HttpGovernmentSchoolFacts;

/** School facts consumer adapter against the school contract double (component result, not integration). */
const GOV_SCHOOL = '01920000-0000-7000-8000-0000000008a1';

function governmentSchoolContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/school')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

/** @return array<string, mixed> */
function govMeta(string $form, string $from, string $to, string $school = GOV_SCHOOL): array
{
    return ['school_id' => $school, 'period' => ['from' => $from, 'to' => $to], 'form' => $form, 'source_version' => 'school.government_school_facts/1',
        'as_of' => '2026-10-11T02:00:00.000+00:00', 'computed_at' => '2026-10-12T09:00:00.000+00:00', 'completeness' => 'complete',
        'revision' => 'sha256:'.str_repeat('a', 64), 'generation' => 1, 'suppression' => ['min_cell' => null, 'cells' => []]];
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $catalog = new ContractCatalog(governmentSchoolContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'government',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/government-school-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->scopes = [];
    $this->facts = new HttpGovernmentSchoolFacts(new WireClient($catalog, $this->double->endpoint(), ['default' => 0.3]),
        function (string $school, string $purpose): CallContext {
            $this->scopes[] = $school;

            return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => $purpose]);
        }, fn (): int => 0);
});

afterEach(function (): void {
    $this->double->stop();
});

it('returns the suppressed facts the school sent, in the scope of that school', function (): void {
    $class = '01920000-0000-7000-8000-0000000008c1';
    $this->double->plan([
        'school.government_school_facts.daily_facts' => ['scenario' => 'success', 'data' => ['result' => ['facts' => [
            'attendance_rate' => null, 'avg_mark' => null, 'students_active_count' => null, 'students_active_by_class' => [$class => null],
            'classes_count' => 1, 'staff_active_count' => 4], 'meta' => govMeta('daily_dashboard', '2026-10-10', '2026-10-10')]]],
        'school.government_school_facts.academic_year_on' => ['scenario' => 'success', 'data' => ['result' => ['facts' => null, 'meta' => govMeta('academic_year', '2026-08-01', '2026-08-01')]]],
    ]);

    expect($this->facts->dailyFacts(GOV_SCHOOL, '2026-10-10'))->toBe(['attendance_rate' => null, 'avg_mark' => null, 'students_active_count' => null,
        'students_active_by_class' => [$class => null], 'classes_count' => 1, 'staff_active_count' => 4,
        'source_provenance' => govMeta('daily_dashboard', '2026-10-10', '2026-10-10')])
        ->and($this->facts->academicYearOn(GOV_SCHOOL, '2026-08-01'))->toBeNull()
        ->and($this->scopes)->toBe([GOV_SCHOOL, GOV_SCHOOL]);
});

it('fails closed on facts about another school or period', function (array $meta): void {
    $this->double->plan(['school.government_school_facts.contingent_counts' => ['scenario' => 'success', 'data' => ['result' => ['facts' => [
        'students_total' => 1, 'students_by_grade' => [], 'admissions_count' => 0, 'withdrawals_count' => 0, 'graduates_count' => 0, 'staff_total' => 0], 'meta' => $meta]]]]);

    expect(fn () => $this->facts->contingentCounts(GOV_SCHOOL, '2026-10-11', '2026-09-01'))->toThrow(CapabilityUnavailable::class);
})->with([
    'other school' => [govMeta('contingent_counts', '2026-09-01', '2026-10-11', '01920000-0000-7000-8000-0000000008a2')],
    'other period' => [govMeta('contingent_counts', '2026-09-01', '2026-10-10')],
    'other form' => [govMeta('report_counts', '2026-09-01', '2026-10-11')],
]);

it('preserves daily source metadata even when the source is partial or missing', function (string $completeness): void {
    $meta = [...govMeta('daily_dashboard', '2026-10-10', '2026-10-10'), 'completeness' => $completeness,
        'as_of' => $completeness === 'missing' ? null : '2026-10-11T02:00:00.000+00:00', 'generation' => $completeness === 'missing' ? 0 : 1];
    $this->double->plan(['school.government_school_facts.daily_facts' => ['scenario' => 'success', 'data' => ['result' => [
        'facts' => ['attendance_rate' => null, 'avg_mark' => null, 'students_active_count' => 0,
            'students_active_by_class' => ['01920000-0000-7000-8000-0000000008c1' => 0],
            'classes_count' => 1, 'staff_active_count' => 0], 'meta' => $meta]]]]);

    expect($this->facts->dailyFacts(GOV_SCHOOL, '2026-10-10')['source_provenance'])->toBe($meta);
})->with(['partial', 'missing']);

it('preserves the full annual source metadata including unknown freshness', function (string $completeness): void {
    $meta = [...govMeta('contingent_counts', '2026-09-01', '2026-10-10'), 'completeness' => $completeness,
        'as_of' => $completeness === 'missing' ? null : '2026-10-11T02:00:00.000+00:00', 'generation' => $completeness === 'missing' ? 0 : 1];
    $this->double->plan(['school.government_school_facts.contingent_counts' => ['scenario' => 'success', 'data' => ['result' => [
        'facts' => ['students_total' => 0, 'students_by_grade' => ['5' => 0], 'admissions_count' => 0, 'withdrawals_count' => 0,
            'graduates_count' => 0, 'staff_total' => 0], 'meta' => $meta]]]]);

    expect($this->facts->contingentCountsWithMeta(GOV_SCHOOL, '2026-10-10', '2026-09-01')['meta'])->toBe($meta);
})->with(['complete', 'partial', 'missing']);

it('fails closed when the school does not answer', function (string $scenario, array $extra): void {
    $this->double->plan(['school.government_school_facts.report_counts' => ['scenario' => $scenario, ...$extra]]);

    try {
        $this->facts->reportCounts(GOV_SCHOOL, '01920000-0000-7000-8000-0000000008b1', '2026-10-11', '2026-09-01');
        $this->fail('expected CapabilityUnavailable');
    } catch (CapabilityUnavailable $e) {
        expect($e->owner)->toBe('school');
    }
})->with([
    'unavailable' => ['unavailable', []],
    'reject' => ['reject', []],
    'timeout' => ['timeout', ['delay_ms' => 900]],
]);
