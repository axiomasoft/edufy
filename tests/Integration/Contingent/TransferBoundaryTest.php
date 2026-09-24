<?php

declare(strict_types=1);

namespace Tests\Integration\Contingent;

use Contingent\Contracts\TransferProcess;
use Contingent\Domain\Models\StudentEnrollment;
use Database\Seeders\DatabaseSeeder;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use LogicException;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;
use PDO;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\DomainEventInbox;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\DomainEventDeliveryJob;
use Platform\Infrastructure\Outbox\OutboxRelay;
use Symfony\Component\Process\Process;
use Tests\Support\EnrollmentFixture;
use Tests\Support\TestResourceGuard;
use Tests\TestCase;
use Throwable;

require_once __DIR__.'/../../../Modules/Contingent/tests/Feature/Enrollment/bootstrap.php';

final class TransferBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        $this->seed(DatabaseSeeder::class);
        User::created(function (User $user): void {
            foreach (NotificationChannel::cases() as $channel) {
                NotificationPreference::factory()->create([
                    'user_id' => $user->id,
                    'category' => 'enrollment',
                    'channel' => $channel,
                    'is_enabled' => $channel === NotificationChannel::InApp,
                ]);
            }
        });
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();

        parent::tearDown();
    }

    public function test_completion_is_hidden_until_commit_and_visible_on_a_reopened_connection(): void
    {
        $fixture = $this->transferFixture();
        $this->accept($fixture);
        $primaryPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $observer = $this->observer();
        $beforePid = (int) $observer->query('SELECT pg_backend_pid()')->fetchColumn();

        DB::beginTransaction();
        try {
            app(TenantContext::class)->runForSchool(
                schoolId: $fixture['b']['school']->id,
                operation: fn () => app(TransferProcess::class)->fire(
                    edge: 'transfer.complete',
                    transferId: $fixture['id'],
                    payload: [],
                    actorId: $fixture['b']['actor']->id,
                ),
            );

            $before = $this->transferRow(connection: $observer, transferId: $fixture['id']);
            self::assertSame('approved', $before['status']);
            self::assertNull($before['completed_at']);
            self::assertSame(0, $this->completedEventCount(connection: $observer, transferId: $fixture['id']));

            DB::commit();
        } catch (Throwable $error) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $error;
        }

        $observer = null;
        $afterObserver = $this->observer();
        $afterPid = (int) $afterObserver->query('SELECT pg_backend_pid()')->fetchColumn();
        $after = $this->transferRow(connection: $afterObserver, transferId: $fixture['id']);
        self::assertSame('completed', $after['status']);
        self::assertNotNull($after['completed_at']);
        self::assertSame(1, $this->completedEventCount(connection: $afterObserver, transferId: $fixture['id']));
        self::assertSame('left', $this->schoolEnrollmentStatus(connection: $afterObserver, enrollmentId: $fixture['enrollment']->enrollmentId));

        fwrite(STDOUT, json_encode([
            'commit_visibility' => 'green',
            'primary_backend_pid' => $primaryPid,
            'observer_before_backend_pid' => $beforePid,
            'observer_after_backend_pid' => $afterPid,
            'transfer_id' => $fixture['id'],
        ], JSON_THROW_ON_ERROR).PHP_EOL);
    }

    public function test_late_completion_failure_rolls_back_state_and_outbox(): void
    {
        $fixture = $this->transferFixture();
        app(TenantContext::class)->runForSchool(
            schoolId: $fixture['a']['school']->id,
            operation: fn () => EnrollmentFixture::run(
                operation: fn () => StudentEnrollment::query()
                    ->whereKey($fixture['enrollment']->classEnrollmentId)
                    ->update(['enrolled_at' => '2026-09-16']),
            ),
        );
        $this->accept($fixture);

        try {
            app(TenantContext::class)->runForSchool(
                schoolId: $fixture['b']['school']->id,
                operation: fn () => app(TransferProcess::class)->fire(
                    edge: 'transfer.complete',
                    transferId: $fixture['id'],
                    payload: [],
                    actorId: $fixture['b']['actor']->id,
                ),
            );
            self::fail('The late class closure must reject completion.');
        } catch (LogicException) {
            self::assertTrue(true);
        }

        $observer = $this->observer();
        $row = $this->transferRow(connection: $observer, transferId: $fixture['id']);
        self::assertSame('approved', $row['status']);
        self::assertNull($row['completed_at']);
        self::assertSame(0, $this->completedEventCount(connection: $observer, transferId: $fixture['id']));
        self::assertSame('active', $this->schoolEnrollmentStatus(connection: $observer, enrollmentId: $fixture['enrollment']->enrollmentId));

        fwrite(STDOUT, json_encode([
            'rollback' => 'green',
            'observer_backend_pid' => (int) $observer->query('SELECT pg_backend_pid()')->fetchColumn(),
            'transfer_id' => $fixture['id'],
        ], JSON_THROW_ON_ERROR).PHP_EOL);
    }

    public function test_real_database_queue_consumes_once_and_duplicate_job_has_no_second_effect(): void
    {
        $queue = (string) config('queue.connections.database.queue');
        config(['queue.default' => 'database']);
        $fixture = $this->transferFixture();
        $this->accept($fixture);
        $this->clearOutboxForSchools($fixture['a']['school']->id, $fixture['b']['school']->id);

        app(TenantContext::class)->runForSchool(
            schoolId: $fixture['b']['school']->id,
            operation: fn () => app(TransferProcess::class)->fire(
                edge: 'transfer.complete',
                transferId: $fixture['id'],
                payload: [],
                actorId: $fixture['b']['actor']->id,
            ),
        );

        $event = app(TenantContext::class)->runForSchool(
            schoolId: $fixture['b']['school']->id,
            operation: function () use ($fixture): DomainEventOutbox {
                $event = DomainEventOutbox::query()
                    ->where('name', 'contingent.transfer.completed')
                    ->get()
                    ->first(fn (DomainEventOutbox $candidate): bool => $candidate->payload['transfer_id'] === $fixture['id']);
                self::assertInstanceOf(DomainEventOutbox::class, $event);

                return $event;
            },
        );
        self::assertSame('pending', $event->status);
        self::assertSame(1, app(OutboxRelay::class)->sweep());
        $claimed = app(TenantContext::class)->runForSchool(
            schoolId: $fixture['b']['school']->id,
            operation: fn (): DomainEventOutbox => DomainEventOutbox::query()->findOrFail($event->id),
        );
        self::assertSame('delivering', $claimed->status);
        self::assertNotNull($claimed->claimed_by);
        self::assertSame(1, DB::table('jobs')->where('queue', $queue)->count());
        self::assertSame(0, DomainEventInbox::query()->where('event_id', $event->id)->count());

        Bus::dispatch((new DomainEventDeliveryJob(
            eventId: $event->id,
            claimToken: $claimed->claimed_by,
            consumerKey: 'notify.route_event',
        ))->onConnection('database')->onQueue($queue));
        self::assertSame(2, DB::table('jobs')->where('queue', $queue)->count());

        $firstWorker = $this->runQueueWorker(queue: $queue);
        $secondWorker = $this->runQueueWorker(queue: $queue);
        self::assertSame(0, $firstWorker->getExitCode(), $firstWorker->getErrorOutput().$firstWorker->getOutput());
        self::assertSame(0, $secondWorker->getExitCode(), $secondWorker->getErrorOutput().$secondWorker->getOutput());

        $delivered = app(TenantContext::class)->runForSchool(
            schoolId: $fixture['b']['school']->id,
            operation: fn (): DomainEventOutbox => DomainEventOutbox::query()->findOrFail($event->id),
        );
        $notificationCount = app(TenantContext::class)->runForSchool(
            schoolId: $fixture['b']['school']->id,
            operation: fn (): int => Notification::query()
                ->get()
                ->filter(fn (Notification $notification): bool => ($notification->data['event_id'] ?? null) === $event->id)
                ->count(),
        );
        self::assertSame('delivered', $delivered->status);
        self::assertSame(1, DomainEventInbox::query()->where('event_id', $event->id)->where('consumer_key', 'notify.route_event')->count());
        self::assertSame(1, $notificationCount);
        self::assertSame(0, DB::table('jobs')->where('queue', $queue)->count());

        fwrite(STDOUT, json_encode([
            'delivery' => 'green',
            'event_id' => $event->id,
            'consumer' => 'notify.route_event',
            'inbox_rows' => 1,
            'notifications' => $notificationCount,
            'worker_exit_codes' => [$firstWorker->getExitCode(), $secondWorker->getExitCode()],
        ], JSON_THROW_ON_ERROR).PHP_EOL);
    }

    /**
     * @return array{
     *     a: array{school: object, class: object, student: User, actor: User},
     *     b: array{school: object, class: object, student: User, actor: User},
     *     enrollment: object,
     *     id: string,
     * }
     */
    private function transferFixture(): array
    {
        $a = enrollmentFixture();
        $enrollment = activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
        $b = enrollmentFixture(student: $a['student']);
        $id = app(TenantContext::class)->runForSchool(
            schoolId: $a['school']->id,
            operation: function () use ($a, $b): string {
                $process = app(TransferProcess::class);
                $id = $process->initiate(payload: [
                    'student_id' => $a['student']->id,
                    'from_school_id' => $a['school']->id,
                    'to_school_id' => $b['school']->id,
                ], actorId: $a['actor']->id);
                $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $a['actor']->id);
                $process->fire(edge: 'transfer.donor_release', transferId: $id, payload: ['agreed_exit_date' => '2026-09-15'], actorId: $a['actor']->id);

                return $id;
            },
        );

        return ['a' => $a, 'b' => $b, 'enrollment' => $enrollment, 'id' => $id];
    }

    private function accept(array $fixture): void
    {
        app(TenantContext::class)->runForSchool(
            schoolId: $fixture['b']['school']->id,
            operation: fn () => app(TransferProcess::class)->fire(
                edge: 'transfer.accept',
                transferId: $fixture['id'],
                payload: [],
                actorId: $fixture['b']['actor']->id,
            ),
        );
    }

    private function observer(): PDO
    {
        $connection = config('database.connections.pgsql');
        $observer = new PDO(
            dsn: "pgsql:host={$connection['host']};port={$connection['port']};dbname={$connection['database']}",
            username: $connection['username'],
            password: $connection['password'],
            options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
        );
        $database = (string) $observer->query('SELECT current_database()')->fetchColumn();
        self::assertSame(TestResourceGuard::databaseName(), $database);

        return $observer;
    }

    /** @return array{status: string, completed_at: ?string} */
    private function transferRow(PDO $connection, string $transferId): array
    {
        $statement = $connection->prepare('SELECT status, completed_at FROM idt_student_transfers WHERE id = :id');
        $statement->execute(['id' => $transferId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return ['status' => (string) $row['status'], 'completed_at' => $row['completed_at']];
    }

    private function completedEventCount(PDO $connection, string $transferId): int
    {
        $statement = $connection->prepare("SELECT count(*) FROM domain_event_outbox WHERE name = 'contingent.transfer.completed' AND payload->>'transfer_id' = :id");
        $statement->execute(['id' => $transferId]);

        return (int) $statement->fetchColumn();
    }

    private function schoolEnrollmentStatus(PDO $connection, string $enrollmentId): string
    {
        $statement = $connection->prepare('SELECT status FROM idt_school_enrollments WHERE id = :id');
        $statement->execute(['id' => $enrollmentId]);

        return (string) $statement->fetchColumn();
    }

    private function clearOutboxForSchools(string ...$schoolIds): void
    {
        foreach ($schoolIds as $schoolId) {
            app(TenantContext::class)->runForSchool(
                schoolId: $schoolId,
                operation: fn () => DomainEventOutbox::query()->delete(),
            );
        }
    }

    private function runQueueWorker(string $queue): Process
    {
        $process = new Process([
            PHP_BINARY,
            'artisan',
            'queue:work',
            'database',
            '--once',
            "--queue={$queue}",
            '--sleep=0',
            '--tries=1',
            '--timeout=30',
            '--no-interaction',
        ], base_path());
        $process->setTimeout(40);
        $process->run();

        return $process;
    }
}
