<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting\Fixtures;

use Edufy\Testing\TestResourceGuard;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Mockery;

/** Fixtures replace only source IO; admission, artisan, bounded worker, owner SQL and fencing are production code. */
final class DailyConsoleFixtureProvider extends ServiceProvider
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
                throw new \LogicException('Console fixture requires the owning runtime LOGIN.');
            }
            $fixture = json_decode((string) file_get_contents(getenv('DAILY_CONSOLE_FIXTURE')), true, flags: JSON_THROW_ON_ERROR);
            $slot = $fixture['slot'];
            DB::select('SELECT set_config(?, ?, false)', ['application_name', 'edufy-console-'.$slot]);
            $event = static function (string $phase) use ($fixture, $login): void {
                file_put_contents($fixture['barrier'].'/'.$fixture['slot'].'.events', json_encode([
                    'phase' => $phase, 'login' => $login, 'transaction_level' => DB::transactionLevel(),
                ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
            };
            $pause = static function (string $phase) use ($fixture, $event): void {
                if (DB::transactionLevel() !== 0) {
                    throw new \LogicException('Source IO or checkpoint barrier is inside a SQL transaction.');
                }
                $event($phase);
                if (($fixture['pause'] ?? null) !== $phase) {
                    return;
                }
                touch($fixture['barrier'].'/'.$fixture['slot'].'.paused');
                $until = microtime(true) + 25;
                while (! is_file($fixture['barrier'].'/'.$fixture['slot'].'.release')) {
                    if (microtime(true) > $until) {
                        throw new \RuntimeException('Console fixture barrier timeout.');
                    }
                    usleep(10_000);
                }
                if ($fixture['fail'] ?? false) {
                    throw new \RuntimeException('Fixture source unavailable.');
                }
            };
            $this->app->instance(LifecycleSchoolDirectory::class, new class($fixture, $pause) implements LifecycleSchoolDirectory
            {
                public function __construct(private array $fixture, private \Closure $pause) {}

                public function schoolIds(): iterable
                {
                    ($this->pause)('directory');
                    foreach ($this->fixture['schools'] as $school) {
                        yield $school;
                        ($this->pause)('directory:partial');
                    }
                }
            });
            $settings = Mockery::mock(SettingsPort::class);
            $settings->shouldReceive('resolve')->andReturnUsing(static fn (string $key): mixed => $key === 'gov.aggregate_suppression_k' ? 5 : null);
            $this->app->instance(SettingsPort::class, $settings);
            $facts = Mockery::mock(GovernmentSchoolFacts::class);
            $facts->shouldReceive('dailyFacts')->andReturnUsing(static function (string $schoolId, string $day) use ($fixture, $pause): array {
                $pause('facts:'.$schoolId.':'.$day);

                return ['attendance_rate' => null, 'avg_mark' => null, 'students_active_count' => 8, 'students_active_by_class' => [],
                    'classes_count' => 1, 'staff_active_count' => $fixture['staff'] ?? 4,
                    'source_provenance' => ['completeness' => 'complete', 'revision' => 'fixture-r1', 'as_of' => $day, 'generation' => 1]];
            });
            $this->app->instance(GovernmentSchoolFacts::class, $facts);
            if (in_array($fixture['pause'] ?? null, ['checkpoint', 'admitted'], true)) {
                DB::connection()->getEventDispatcher()->listen(TransactionCommitted::class, static function () use ($pause, $fixture): void {
                    if (DB::transactionLevel() !== 0) {
                        return;
                    }
                    $query = DB::table('gov_projection_generations');
                    $phase = $fixture['pause'];
                    $ready = $phase === 'admitted'
                        ? $query->where('status', 'pending')->exists()
                        : $query->where('status', 'building')->whereNotNull('checkpoint')->exists();
                    if ($ready) {
                        $pause($phase);
                    }
                });
            }
            if ($fixture['expire_on_insert'] ?? false) {
                DB::listen(static function ($query): void {
                    if (str_starts_with($query->sql, 'insert into "gov_ministry_school_stats_daily"')) {
                        DB::table('gov_projection_generations')->where('status', 'building')
                            ->update(['lease_expires_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
                    }
                });
            }
            $event('boot');
        });
    }
}
