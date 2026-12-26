<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Carbon\CarbonImmutable;
use Edufy\Runtime\Observability\ProgressHeartbeat;
use Edufy\Runtime\Service;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class ProgressCheckTest extends TestCase
{
    use BootsRuntimeApp {
        setUp as private setUpRuntimeApp;
        tearDown as private tearDownRuntimeApp;
    }

    private const NOW = '2026-11-29T12:00:00+00:00';

    private string $path;

    /** @var array<string, string|false> */
    private array $progressEnv = [];

    protected function setUp(): void
    {
        $this->setUpRuntimeApp();
        foreach (['EDUFY_PROGRESS_PATH', 'EDUFY_PROCESS_ROLE'] as $name) {
            $this->progressEnv[$name] = getenv($name);
        }
        $this->path = $this->base.'/progress.json';
        putenv('EDUFY_PROGRESS_PATH='.$this->path);
        putenv('EDUFY_PROCESS_ROLE');
        CarbonImmutable::setTestNow(CarbonImmutable::parse(self::NOW));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        foreach ($this->progressEnv as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        $this->tearDownRuntimeApp();
    }

    /** @param array<string, string> $options */
    private function progress(Application $app, string $role, int $exitCode, array $options = []): array
    {
        $kernel = $app->make(Kernel::class);
        self::assertSame($exitCode, $kernel->call('runtime:progress-check', ['role' => $role] + $options));
        $output = $kernel->output();
        self::assertSame(1, substr_count($output, "\n"), $output);

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_fresh_heartbeat_at_the_age_limit_passes_without_refreshing_the_file(): void
    {
        $app = $this->app('school');
        $app->make(ProgressHeartbeat::class)->beat('school', 'worker', 'queue:work', now: CarbonImmutable::now()->subSeconds(10));
        $contents = file_get_contents($this->path);
        $mtime = 946684800;
        self::assertTrue(touch($this->path, $mtime));

        self::assertSame([
            'service' => 'school',
            'role' => 'worker',
            'status' => 'ok',
            'reason' => 'ok',
            'age_seconds' => 10,
            'max_age_seconds' => 10,
        ], $this->progress($app, 'worker', 0, ['--max-age' => '10']));

        clearstatcache(true, $this->path);
        self::assertSame($mtime, filemtime($this->path));
        self::assertSame($contents, file_get_contents($this->path));
        self::assertSame('2026-11-29T11:59:50+00:00', json_decode($contents, true, flags: JSON_THROW_ON_ERROR)['updated_at']);
    }

    public function test_explicit_path_takes_precedence_over_the_environment_path(): void
    {
        $path = $this->base.'/explicit.json';
        (new ProgressHeartbeat($path))->beat('school', 'scheduler', 'schedule:run');

        self::assertSame('ok', $this->progress($this->app('school'), 'scheduler', 0, ['--path' => $path])['status']);
        self::assertFileDoesNotExist($this->path);
    }

    /** @return iterable<string, array{0: array|string|null, 1: string, 2?: int}> */
    public static function unhealthyHeartbeats(): iterable
    {
        yield 'stale' => [['updated_at' => '2026-11-29T11:57:59+00:00'], 'stale', 121];
        yield 'missing' => [null, 'missing'];
        yield 'corrupt' => ['{bad JSON', 'corrupt'];
        yield 'scalar JSON' => ['42', 'corrupt'];
        yield 'wrong service' => [['service' => 'admin'], 'service_mismatch'];
        yield 'wrong role' => [['role' => 'worker'], 'role_mismatch'];
        yield 'nonzero exit code' => [['exit_code' => 1], 'nonzero_exit'];
        yield 'string exit code' => [['exit_code' => '0'], 'nonzero_exit'];
        yield 'missing exit code' => [['exit_code' => null], 'nonzero_exit'];
        yield 'relative date' => [['updated_at' => 'now'], 'invalid_timestamp'];
        yield 'invalid calendar date' => [['updated_at' => '2026-02-30T12:00:00+00:00'], 'invalid_timestamp'];
        yield 'nonstring timestamp' => [['updated_at' => 42], 'invalid_timestamp'];
        yield 'missing timestamp' => [['updated_at' => null], 'invalid_timestamp'];
        yield 'future timestamp' => [['updated_at' => '2026-11-29T12:01:00+00:00'], 'future_timestamp', -60];
        yield 'future timestamp just beyond the skew limit' => [['updated_at' => '2026-11-29T12:00:05.001Z'], 'future_timestamp', -5];
    }

    #[DataProvider('unhealthyHeartbeats')]
    public function test_progress_check_fails_closed(array|string|null $heartbeat, string $reason, ?int $age = null): void
    {
        if (is_array($heartbeat)) {
            $heartbeat = json_encode(array_filter($heartbeat + [
                'service' => 'school',
                'role' => 'scheduler',
                'command' => 'schedule:run',
                'exit_code' => 0,
                'updated_at' => self::NOW,
            ], static fn (mixed $value): bool => $value !== null), JSON_THROW_ON_ERROR);
        }
        if ($heartbeat !== null) {
            file_put_contents($this->path, $heartbeat);
        }

        self::assertSame([
            'service' => 'school',
            'role' => 'scheduler',
            'status' => 'fail',
            'reason' => $reason,
            'age_seconds' => $age,
            'max_age_seconds' => 120,
        ], $this->progress($this->app('school'), 'scheduler', 1));
    }

    public function test_future_skew_at_the_limit_passes(): void
    {
        $app = $this->app('school');
        $app->make(ProgressHeartbeat::class)->beat('school', 'worker', 'queue:work', now: CarbonImmutable::now()->addSeconds(5));

        self::assertSame(-5, $this->progress($app, 'worker', 0)['age_seconds']);
    }

    public function test_heartbeat_writer_rejects_an_unknown_role(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ProgressHeartbeat)->beat('school', 'http', 'serve');
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function invalidArguments(): iterable
    {
        yield 'wrong role' => ['http', '120', 'invalid_role'];
        yield 'zero max age' => ['worker', '0', 'invalid_max_age'];
        yield 'negative max age' => ['worker', '-1', 'invalid_max_age'];
        yield 'fractional max age' => ['worker', '1.5', 'invalid_max_age'];
    }

    #[DataProvider('invalidArguments')]
    public function test_progress_check_rejects_invalid_arguments(string $role, string $maxAge, string $reason): void
    {
        self::assertSame($reason, $this->progress($this->app('school'), $role, 2, ['--max-age' => $maxAge])['reason']);
    }

    public function test_worker_loop_and_processed_job_each_record_progress(): void
    {
        putenv('EDUFY_PROCESS_ROLE=worker');
        $app = $this->app('school');

        foreach ([new Looping('database', 'school'), new JobProcessed('database', $this->createStub(Job::class))] as $event) {
            $now = CarbonImmutable::now()->addSecond();
            CarbonImmutable::setTestNow($now);
            $app['events']->dispatch($event);

            self::assertSame([
                'service' => 'school',
                'role' => 'worker',
                'command' => 'queue:work',
                'exit_code' => 0,
                'updated_at' => $now->toIso8601String(),
            ], json_decode(file_get_contents($this->path), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    /** @return iterable<string, array{0: ?string}> */
    public static function nonWorkerRoles(): iterable
    {
        yield 'unset' => [null];
        yield 'http' => ['http'];
        yield 'scheduler' => ['scheduler'];
    }

    #[DataProvider('nonWorkerRoles')]
    public function test_queue_events_are_ignored_outside_the_worker_role(?string $role): void
    {
        if ($role !== null) {
            putenv('EDUFY_PROCESS_ROLE='.$role);
        }
        $app = $this->app('school');
        $app['events']->dispatch(new Looping('database', 'school'));
        $app['events']->dispatch(new JobProcessed('database', $this->createStub(Job::class)));

        self::assertFileDoesNotExist($this->path);
    }

    public function test_failed_heartbeat_write_does_not_interrupt_the_queue(): void
    {
        putenv('EDUFY_PROCESS_ROLE=worker');
        putenv('EDUFY_PROGRESS_PATH='.$this->base.'/storage');
        $app = $this->app('school');

        $app['events']->dispatch(new Looping('database', 'school'));
        $app['events']->dispatch(new JobProcessed('database', $this->createStub(Job::class)));

        self::assertDirectoryExists($this->base.'/storage');
        self::assertSame([], glob($this->base.'/.edufy-progress-*'));
    }

    public function test_scheduler_records_the_exit_code_from_schedule_run(): void
    {
        putenv('EDUFY_PROCESS_ROLE=scheduler');
        $app = $this->app('school');
        $app['events']->dispatch(new CommandFinished('schedule:run', new ArrayInput([]), new BufferedOutput, 7));

        self::assertSame([
            'service' => 'school',
            'role' => 'scheduler',
            'command' => 'schedule:run',
            'exit_code' => 7,
            'updated_at' => self::NOW,
        ], json_decode(file_get_contents($this->path), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('nonzero_exit', $this->progress($app, 'scheduler', 1)['reason']);
    }

    /** @return iterable<string, array{0: ?string, 1: string}> */
    public static function ignoredSchedulerEvents(): iterable
    {
        yield 'metrics' => ['scheduler', 'runtime:metrics'];
        yield 'scheduler parent' => ['scheduler', 'schedule:work'];
        yield 'inexact command name' => ['scheduler', 'schedule:run-extra'];
        yield 'wrong role' => ['worker', 'schedule:run'];
        yield 'unset role' => [null, 'schedule:run'];
    }

    #[DataProvider('ignoredSchedulerEvents')]
    public function test_scheduler_only_records_the_exact_schedule_run_command_for_its_role(?string $role, string $command): void
    {
        if ($role !== null) {
            putenv('EDUFY_PROCESS_ROLE='.$role);
        }
        $app = $this->app('school');
        $app['events']->dispatch(new CommandFinished($command, new ArrayInput([]), new BufferedOutput, 0));

        self::assertFileDoesNotExist($this->path);
    }

    public function test_real_console_schedule_run_records_progress_with_no_due_tasks(): void
    {
        $prevEnv = $_ENV['APP_ENV'] ?? null;
        $prevServer = $_SERVER['APP_ENV'] ?? null;
        $prevSigning = getenv('TENANT_QUEUE_SIGNING_KEY');
        unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
        putenv('APP_ENV=production');
        putenv('EDUFY_PROCESS_ROLE=scheduler');
        putenv('TENANT_QUEUE_SIGNING_KEY='.str_repeat('k', 48));
        try {
            $app = Service::configure(basePath: $this->base, id: 'school')->create();
            $kernel = $app->make(Kernel::class);
            $kernel->bootstrap();
            $app['config']->set('cache.default', 'array');

            self::assertTrue($app->environment('production'));
            self::assertSame([], $app->make(Schedule::class)->events());
            self::assertSame(0, $kernel->call('schedule:run'));
            self::assertStringContainsString('No scheduled commands are ready to run.', $kernel->output());
            self::assertSame('ok', $this->progress($app, 'scheduler', 0)['reason']);
        } finally {
            if ($prevEnv === null) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $prevEnv;
            }
            if ($prevServer === null) {
                unset($_SERVER['APP_ENV']);
            } else {
                $_SERVER['APP_ENV'] = $prevServer;
            }
            putenv($prevSigning === false ? 'TENANT_QUEUE_SIGNING_KEY' : 'TENANT_QUEUE_SIGNING_KEY='.$prevSigning);
        }
    }

    public function test_progress_check_does_not_connect_to_the_database_during_an_outage(): void
    {
        $app = $this->app('school');
        $database = $app->make(DatabaseManager::class);
        $attempts = 0;
        $database->extend($database->getDefaultConnection(), static function () use (&$attempts): never {
            $attempts++;

            throw new RuntimeException('Database unavailable');
        });
        $app->make(ProgressHeartbeat::class)->beat('school', 'worker', 'queue:work');

        self::assertSame('ok', $this->progress($app, 'worker', 0)['reason']);
        self::assertSame(0, $attempts);
    }
}
