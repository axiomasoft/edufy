<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting\Fixtures;

use Edufy\Testing\TestResourceGuard;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Domain\Reporting\AnnualReportSource;
use Government\Tests\Fixtures\SyntheticAnnualSource;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Mockery;

/** Only source IO is replaced. Both commands, generation SQL, tenant guard and runtime LOGIN are production. */
final class AnnualConsoleFixtureProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->booted(function (): void {
            foreach (['testing' => 'app/testing', 'local' => 'app/private', 'public' => 'app/public'] as $disk => $path) {
                config(['filesystems.disks.'.$disk => ['driver' => 'local', 'root' => TestResourceGuard::storageRoot().'/'.$path, 'throw' => true]]);
            }
            TestResourceGuard::assertSafe($this->app);
            config(['database.connections.pgsql.username' => getenv('EDUFY_TEST_OWNER_RUNTIME'),
                'database.connections.pgsql.password' => getenv('EDUFY_TEST_OWNER_PASSWORD')]);
            DB::purge('pgsql');
            $login = DB::selectOne('SELECT session_user AS login')->login;
            if ($login !== 'government_runtime') {
                throw new \LogicException('Annual console requires the owning runtime LOGIN.');
            }
            $fixture = json_decode((string) file_get_contents(getenv('ANNUAL_CONSOLE_FIXTURE')), true, flags: JSON_THROW_ON_ERROR);
            DB::select('SELECT set_config(?, ?, false)', ['application_name', 'edufy-annual-'.$fixture['slot']]);
            $event = static function (string $phase) use ($fixture, $login): void {
                file_put_contents($fixture['barrier'].'/'.$fixture['slot'].'.events', json_encode([
                    'phase' => $phase, 'login' => $login, 'transaction_level' => DB::transactionLevel(),
                ], JSON_THROW_ON_ERROR).'
', FILE_APPEND);
            };
            $pause = static function (string $phase) use ($fixture, $event): void {
                if (DB::transactionLevel() !== 0) {
                    throw new \LogicException('Annual owner IO/barrier is inside SQL locks.');
                }
                $event($phase);
                if (($fixture['pause'] ?? null) !== $phase) {
                    return;
                }
                touch($fixture['barrier'].'/'.$fixture['slot'].'.paused');
                // Released by the test, never by a clock; a removed barrier dir means the test ended (the parent's Process
                // timeout is the hang guard).
                while (! is_file($fixture['barrier'].'/'.$fixture['slot'].'.release')) {
                    if (! is_dir($fixture['barrier'])) {
                        throw new \RuntimeException('Annual console barrier abandoned.');
                    }
                    usleep(10_000);
                }
                if ($fixture['fail'] ?? false) {
                    throw new \RuntimeException('Fixture annual source unavailable.');
                }
            };
            // Local membership is authoritative here. Platform acknowledgements must never become its roster.
            $directory = Mockery::mock(LifecycleSchoolDirectory::class);
            $directory->shouldNotReceive('schoolIds');
            $this->app->instance(LifecycleSchoolDirectory::class, $directory);
            $settings = Mockery::mock(SettingsPort::class);
            $settings->shouldReceive('resolve')->andReturnUsing(static function (string $key) use ($pause): mixed {
                $pause('settings');

                return $key === 'gov.contingent_wave_rollout_date' ? '2025-09-01' : null;
            });
            $this->app->instance(SettingsPort::class, $settings);
            $facts = Mockery::mock(GovernmentSchoolFacts::class);
            $facts->shouldReceive('academicYearOn')->andReturnUsing(static function (string $schoolId) use ($fixture, $pause): ?array {
                $pause('facts:'.$schoolId);

                return ($fixture['missing_year'] ?? false) ? null : ['id' => '01920000-0000-7000-8000-0000000005a1', 'name' => '2025/2026', 'starts_on' => '2025-09-01'];
            });
            $meta = static fn (string $completeness): array => ['completeness' => $completeness, 'revision' => 'fixture-r1',
                'as_of' => '2026-06-30T00:00:00Z', 'computed_at' => '2026-07-01T00:00:00Z', 'generation' => 1];
            $facts->shouldReceive('contingentCountsWithMeta')->andReturnUsing(static function () use ($fixture, $pause, $meta): array {
                $pause('contingent');

                return ['facts' => ['students_total' => $fixture['students'] ?? 12, 'students_by_grade' => ['1' => $fixture['students'] ?? 12],
                    'admissions_count' => 1, 'withdrawals_count' => 0, 'graduates_count' => 0, 'staff_total' => 4],
                    'meta' => $meta($fixture['contingent_completeness'] ?? 'complete')];
            });
            $facts->shouldReceive('reportCountsWithMeta')->andReturnUsing(static function () use ($fixture, $pause, $meta): array {
                $pause('report');

                return ['facts' => ['certificates_issued_count' => 2, 'certificates_with_honors_count' => 1, 'staff_by_category' => [],
                    'gia_participants_count' => 3, 'gia_passed_count' => 2],
                    'meta' => $meta($fixture['report_completeness'] ?? 'complete')];
            });
            $this->app->instance(GovernmentSchoolFacts::class, $facts);
            require_once dirname(__DIR__, 3).'/Fixtures/SyntheticAnnualSource.php';
            $date = DB::table('gov_projection_generations')->where('kind', 'annual_contingent')->whereIn('status', ['pending', 'building'])
                ->orderByRaw("CASE WHEN status='building' THEN 0 ELSE 1 END")->orderBy('id')->value('window_from') ?? '2026-06-30';
            $rows = [];
            foreach ($fixture['schools'] as $school) {
                $row = SyntheticAnnualSource::bundle($school, $fixture['ministry'], $date, $fixture['students'] ?? 12);
                if (isset($fixture['report_completeness'])) {
                    $row->completeness = $fixture['report_completeness'];
                }
                $rows[$school] = $row;
            }
            $source = new SyntheticAnnualSource($rows, $pause);
            $source->overrides = $fixture['manifest_overrides'] ?? [];
            $this->app->instance(AnnualReportSource::class, $source);
            if (($fixture['pause'] ?? null) === 'membership') {
                DB::listen(static function ($query) use ($pause): void {
                    if (str_starts_with($query->sql, 'select "school_id", "ministry_id" from "org_school_ministry_history"')) {
                        $pause('membership');
                    }
                });
            }
            if (in_array($fixture['pause'] ?? null, ['checkpoint', 'admitted', 'finalize', 'membership-committed', 'official-checkpoint'], true)) {
                DB::connection()->getEventDispatcher()->listen(TransactionCommitted::class, static function () use ($pause, $fixture): void {
                    if (DB::transactionLevel() !== 0) {
                        return;
                    }
                    $query = DB::table('gov_projection_generations')->where('kind', 'annual_contingent');
                    $phase = $fixture['pause'];
                    $ready = match ($phase) {
                        'membership-committed' => $query->where('status', 'building')->whereNotNull('school_ids_snapshot')->whereNull('checkpoint')->exists(),
                        'admitted' => $query->where('status', 'pending')->exists(),
                        'checkpoint' => $query->where('status', 'building')->whereNotNull('checkpoint')->exists(),
                        'official-checkpoint' => $query->where('checkpoint->phase', 'official')->exists(),
                        'finalize' => $query->where('status', 'building')->where('school_ids_snapshot', '[]')->exists(),
                    };
                    if ($ready) {
                        $pause($phase);
                    }
                });
            }
            if ($fixture['expire_on_insert'] ?? false) {
                DB::listen(static function ($query): void {
                    if (str_starts_with($query->sql, 'insert into "gov_school_contingent_snapshots"')) {
                        DB::table('gov_projection_generations')->where('kind', 'annual_contingent')->where('status', 'building')
                            ->update(['lease_expires_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
                    }
                });
            }
            $event('boot');
        });
    }
}
