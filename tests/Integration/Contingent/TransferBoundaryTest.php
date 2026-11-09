<?php

declare(strict_types=1);

namespace Tests\Integration\Contingent;

use Contingent\Contracts\TransferProcess;
use Database\Seeders\DatabaseSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;
use PDO;
use Platform\Domain\Models\DomainEventInbox;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\DomainEventDeliveryJob;
use Platform\Infrastructure\Outbox\OutboxRelay;
use SchoolOrg\Tests\Support\EnrollmentOrderFixture;
use Symfony\Component\Process\Process;
use Tests\Support\TestResourceGuard;
use Tests\TestCase;

require_once __DIR__.'/../../../modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

/** @phpstan-type TransferFixture array{a: array{school: \SchoolOrg\Domain\Models\School, class: \SchoolOrg\Domain\Models\SchoolClass, student: User, actor: User}, b: array{school: \SchoolOrg\Domain\Models\School, class: \SchoolOrg\Domain\Models\SchoolClass, student: User, actor: User}, enrollment: \Contingent\Contracts\EnrollmentData, id: string} */
// C1.1: the commit-visibility and rollback cases moved to modules/school/Contingent/tests/Feature/Transfer/TransferBoundaryTest.php;
// the cross-service delivery case below waits for the consumer owners (notifications/clubs, C1.2).
final class TransferBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $command = $this->artisan('migrate:fresh', ['--force' => true]);
        self::assertInstanceOf(PendingCommand::class, $command);
        $command->assertExitCode(0);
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

    public function test_real_database_queue_consumes_once_and_duplicate_job_has_no_second_effect(): void
    {
        $queue = config('queue.connections.database.queue');
        self::assertIsString($queue);
        config(['queue.default' => 'database']);
        $fixture = $this->transferFixture();
        $this->accept($fixture);
        $this->clearOutboxForSchools($fixture['a']['school']->id, $fixture['b']['school']->id);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['b']['school']->id), fn () => app(TransferProcess::class)->fire(
            edge: 'transfer.complete',
            transferId: $fixture['id'],
            payload: [],
            actorId: $fixture['b']['actor']->id,
        ));

        $event = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['b']['school']->id), function () use ($fixture): DomainEventOutbox {
            $event = DomainEventOutbox::query()
                ->where('name', 'contingent.transfer.completed')
                ->get()
                ->first(fn (DomainEventOutbox $candidate): bool => $candidate->payload['transfer_id'] === $fixture['id']);
            self::assertInstanceOf(DomainEventOutbox::class, $event);

            return $event;
        });
        $closureEvent = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['a']['school']->id), fn (): DomainEventOutbox => DomainEventOutbox::query()
            ->where('name', 'contingent.school_enrollment.closed')
            ->get()
            ->sole(fn (DomainEventOutbox $candidate): bool => ($candidate->payload['enrollment_id'] ?? null) === $fixture['enrollment']->enrollmentId));
        self::assertSame('pending', $event->status);
        self::assertSame('pending', $closureEvent->status);
        self::assertSame(2, app(OutboxRelay::class)->sweep());
        $claimed = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['b']['school']->id), fn (): DomainEventOutbox => DomainEventOutbox::query()->findOrFail($event->id));
        $claimedClosure = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['a']['school']->id), fn (): DomainEventOutbox => DomainEventOutbox::query()->findOrFail($closureEvent->id));
        self::assertSame('delivering', $claimed->status);
        self::assertNotNull($claimed->claimed_by);
        self::assertSame('delivering', $claimedClosure->status);
        self::assertNotNull($claimedClosure->claimed_by);
        self::assertSame(3, DB::table('jobs')->where('queue', $queue)->count());
        self::assertSame(0, DomainEventInbox::query()->where('event_id', $event->id)->count());

        Bus::dispatch((new DomainEventDeliveryJob(
            eventId: $event->id,
            claimToken: $claimed->claimed_by,
            consumerKey: 'notify.route_event',
        ))->onConnection('database')->onQueue($queue));
        self::assertSame(4, DB::table('jobs')->where('queue', $queue)->count());

        $workers = [];
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $worker = $this->runQueueWorker(queue: $queue);
            self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput().$worker->getOutput());
            $workers[] = $worker;
        }

        $delivered = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['b']['school']->id), fn (): DomainEventOutbox => DomainEventOutbox::query()->findOrFail($event->id));
        $deliveredClosure = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['a']['school']->id), fn (): DomainEventOutbox => DomainEventOutbox::query()->findOrFail($closureEvent->id));
        $notificationCount = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['b']['school']->id), fn (): int => Notification::query()
            ->get()
            ->filter(fn (Notification $notification): bool => ($notification->data['event_id'] ?? null) === $event->id)
            ->count());
        self::assertSame('delivered', $delivered->status);
        self::assertSame('delivered', $deliveredClosure->status);
        self::assertSame(1, DomainEventInbox::query()->where('event_id', $event->id)->where('consumer_key', 'notify.route_event')->count());
        self::assertSame(1, DomainEventInbox::query()->where('event_id', $closureEvent->id)->where('consumer_key', 'notify.route_event')->count());
        self::assertSame(1, DomainEventInbox::query()->where('event_id', $closureEvent->id)->where('consumer_key', 'clubs.close_school_memberships')->count());
        self::assertSame(1, $notificationCount);
        self::assertSame(0, DB::table('jobs')->where('queue', $queue)->count());

        fwrite(STDOUT, json_encode([
            'delivery' => 'green',
            'event_id' => $event->id,
            'consumer' => 'notify.route_event',
            'inbox_rows' => 1,
            'notifications' => $notificationCount,
            'closure_event_id' => $closureEvent->id,
            'worker_exit_codes' => array_map(fn (Process $worker): ?int => $worker->getExitCode(), $workers),
        ], JSON_THROW_ON_ERROR).PHP_EOL);
    }

    /** @return TransferFixture */
    private function transferFixture(): array
    {
        $a = enrollmentFixture();
        $enrollment = activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
        $b = enrollmentFixture(student: $a['student']);
        $id = app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $b): string {
            $process = app(TransferProcess::class);
            $id = $process->initiate(payload: [
                'student_id' => $a['student']->id,
                'from_school_id' => $a['school']->id,
                'to_school_id' => $b['school']->id,
            ], actorId: $a['actor']->id);
            $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $a['actor']->id);
            $process->fire(edge: 'transfer.donor_release', transferId: $id, payload: EnrollmentOrderFixture::payload(['agreed_exit_date' => '2026-09-15'], edge: 'transfer.donor_release', subjectId: $id), actorId: $a['actor']->id);

            return $id;
        });

        return ['a' => $a, 'b' => $b, 'enrollment' => $enrollment, 'id' => $id];
    }

    /** @param TransferFixture $fixture */
    private function accept(array $fixture): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['b']['school']->id), fn () => app(TransferProcess::class)->fire(
            edge: 'transfer.accept',
            transferId: $fixture['id'],
            payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $fixture['id']),
            actorId: $fixture['b']['actor']->id,
        ));
    }

    private function scalar(PDO $connection, string $query): string
    {
        $statement = $connection->query($query);
        self::assertInstanceOf(\PDOStatement::class, $statement);
        $value = $statement->fetchColumn();
        self::assertTrue(is_scalar($value));

        return (string) $value;
    }

    private function observer(): PDO
    {
        /** @var array{host:string,port:int,database:string,username:string,password:string} $connection */
        $connection = config('database.connections.pgsql');
        $observer = new PDO(
            dsn: "pgsql:host={$connection['host']};port={$connection['port']};dbname={$connection['database']}",
            username: $connection['username'],
            password: $connection['password'],
            options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
        );
        $database = (string) $this->scalar($observer, 'SELECT current_database()');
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

        self::assertIsString($row['status']);
        self::assertTrue(is_string($row['completed_at']) || $row['completed_at'] === null);

        return ['status' => $row['status'], 'completed_at' => $row['completed_at']];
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
            app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), fn () => DomainEventOutbox::query()->delete());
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
