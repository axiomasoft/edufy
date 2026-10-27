<?php

declare(strict_types=1);

use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Analytics\Infrastructure\Government\GovernmentSchoolFactsFeedReader;
use Analytics\Infrastructure\Messaging\SchoolFactsPublisher;
use Analytics\Presentation\Console\ObserveSchoolFactSourcesCommand;
use Contingent\Contracts\ContingentSourceCheckpoints;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\JournalSourceCheckpoints;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

function sourceCheckpointTenant(string $school, Closure $work): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $school), $work);
}

it('collects explicit source checkpoints without publication or changing missing and partial feeds', function (): void {
    $school = School::factory()->create()->id;
    $options = ['--school' => $school, '--from' => '2026-10-10', '--to' => '2026-10-10'];
    [$journal, $contingent] = sourceCheckpointTenant($school, function () use ($school): array {
        app(JournalSourceCheckpoints::class)->observe($school, '2026-10-10');
        app(ContingentSourceCheckpoints::class)->observe($school, '2026-10-10', '2026-10-10');

        return [app(JournalSourceCheckpoints::class)->observe($school, '2026-10-10'),
            app(ContingentSourceCheckpoints::class)->observe($school, '2026-10-10', '2026-10-10')];
    });
    $this->artisan('analytics:school-fact-sources-observe', $options + ['--source' => 'journal'])
        ->expectsOutput(json_encode($journal, JSON_THROW_ON_ERROR))->assertSuccessful();
    $this->artisan('analytics:school-fact-sources-observe', $options + ['--source' => 'contingent'])
        ->expectsOutput(json_encode($contingent, JSON_THROW_ON_ERROR))->assertSuccessful();
    sourceCheckpointTenant($school, function () use ($school, $journal, $contingent): void {
        $feed = app(GovernmentSchoolFactsFeedReader::class);
        expect($feed->daily($school, '2026-10-10', 5)['meta']['completeness'])->toBe('missing')
            ->and($feed->contingent($school, '2026-10-10', '2026-10-10')['meta']['completeness'])->toBe('partial')
            ->and(app(JournalSourceCheckpoints::class)->observe($school, '2026-10-10'))->toBe($journal)
            ->and(app(ContingentSourceCheckpoints::class)->observe($school, '2026-10-10', '2026-10-10'))->toBe($contingent)
            ->and(SchoolAnalyticsDaily::query()->count())->toBe(0);
    });
    expect(DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->count())->toBe(0);
});

it('uses only owner contracts and value arrays for exact source observation CLI output', function (): void {
    $parameters = (new ReflectionMethod(ObserveSchoolFactSourcesCommand::class, 'handle'))->getParameters();
    expect(array_map(fn (ReflectionParameter $parameter): string => $parameter->getType()->getName(), $parameters))
        ->toBe([TenantContext::class, JournalSourceCheckpoints::class, ContingentSourceCheckpoints::class]);
    $school = '01920000-0000-7000-8000-00000000b001';
    $journal = ['school_id' => $school, 'period_from' => '2026-10-10', 'period_to' => '2026-10-10',
        'source_revision' => 'sha256:'.str_repeat('a', 64), 'completeness' => 'partial',
        'row_counts' => ['attendance' => 2, 'marks' => 1], 'gaps' => ['authoritative_daily_closure_missing']];
    $contingent = ['school_id' => $school, 'period_from' => '2026-09-01', 'period_to' => '2026-10-10',
        'source_revision' => 'sha256:'.str_repeat('b', 64), 'completeness' => 'partial',
        'row_counts' => ['school_enrollments' => 3, 'class_enrollments' => 2, 'staff' => 1],
        'gaps' => ['verified_opening_baseline_missing', 'authoritative_change_frontier_missing', 'undated_employment']];
    $journalContract = Mockery::mock(JournalSourceCheckpoints::class);
    $journalContract->shouldReceive('observe')->once()->with($school, '2026-10-10', 7)
        ->andReturnUsing(function () use ($school, $journal): array {
            app(TenantContext::class)->assertKey(new TenantKey('school', $school));
            expect(DB::transactionLevel())->toBeGreaterThan(0);

            return $journal;
        });
    $contingentContract = Mockery::mock(ContingentSourceCheckpoints::class);
    $contingentContract->shouldReceive('observe')->once()->with($school, '2026-09-01', '2026-10-10', 7)
        ->andReturnUsing(function () use ($school, $contingent): array {
            app(TenantContext::class)->assertKey(new TenantKey('school', $school));
            expect(DB::transactionLevel())->toBeGreaterThan(0);

            return $contingent;
        });
    app()->instance(JournalSourceCheckpoints::class, $journalContract);
    app()->instance(ContingentSourceCheckpoints::class, $contingentContract);
    $options = ['--school' => $school, '--from' => '2026-10-10', '--to' => '2026-10-10', '--row-limit' => '7'];
    $this->artisan('analytics:school-fact-sources-observe', $options + ['--source' => 'journal'])
        ->expectsOutput(json_encode($journal, JSON_THROW_ON_ERROR))->assertSuccessful();
    $this->artisan('analytics:school-fact-sources-observe', array_replace($options, ['--from' => '2026-09-01']))
        ->expectsOutput(json_encode($contingent, JSON_THROW_ON_ERROR))->assertSuccessful();
});

it('rejects invalid source observation CLI options before invoking owner contracts', function (): void {
    $journal = Mockery::mock(JournalSourceCheckpoints::class);
    $journal->shouldNotReceive('observe');
    $contingent = Mockery::mock(ContingentSourceCheckpoints::class);
    $contingent->shouldNotReceive('observe');
    app()->instance(JournalSourceCheckpoints::class, $journal);
    app()->instance(ContingentSourceCheckpoints::class, $contingent);
    $options = ['--school' => '01920000-0000-7000-8000-00000000b001', '--from' => '2026-10-10', '--to' => '2026-10-10'];
    foreach ([['--school' => 'invalid'], ['--source' => 'unsupported'], ['--row-limit' => '0'],
        ['--row-limit' => '10001'], ['--source' => 'journal', '--to' => '2026-10-11']] as $invalid) {
        $this->artisan('analytics:school-fact-sources-observe', array_replace($options, $invalid))
            ->expectsOutput('A school UUID, supported source and bounded interval/row limit are required.')->assertFailed();
    }
});

it('preserves owner source observation failures as exact CLI errors', function (): void {
    $school = '01920000-0000-7000-8000-00000000b001';
    $journal = Mockery::mock(JournalSourceCheckpoints::class);
    $journal->shouldReceive('observe')->once()->with($school, '2026-10-10', 1)
        ->andThrow(new LengthException('Journal observation exceeds its row limit; no checkpoint was recorded.'));
    $contingent = Mockery::mock(ContingentSourceCheckpoints::class);
    $contingent->shouldNotReceive('observe');
    app()->instance(JournalSourceCheckpoints::class, $journal);
    app()->instance(ContingentSourceCheckpoints::class, $contingent);
    $this->artisan('analytics:school-fact-sources-observe', ['--school' => $school, '--source' => 'journal',
        '--from' => '2026-10-10', '--to' => '2026-10-10', '--row-limit' => '1'])
        ->expectsOutput('Journal observation exceeds its row limit; no checkpoint was recorded.')->assertFailed();
});
