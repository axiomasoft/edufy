<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Transfer;

use Contingent\Contracts\TransferProcess;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Tests\Support\ScriptedTransferNotifications;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\EnrollmentFixture;
use SchoolOrg\Tests\Support\EnrollmentOrderFixture;
use Tests\TestCase;
use Throwable;

require_once dirname(__DIR__).'/Enrollment/bootstrap.php';

/**
 * C1.1: moved from tests/Integration/Contingent (commit visibility and late-failure rollback seen from a second
 * connection). The cross-service delivery case (database queue into notifications/clubs consumers) stays with
 * C1.2/the consumer owners in the root file.
 *
 * @phpstan-type TransferFixture array{a: array{school: \SchoolOrg\Domain\Models\School, class: \SchoolOrg\Domain\Models\SchoolClass, student: User, actor: User}, b: array{school: \SchoolOrg\Domain\Models\School, class: \SchoolOrg\Domain\Models\SchoolClass, student: User, actor: User}, enrollment: \Contingent\Contracts\EnrollmentData, id: string}
 */
final class TransferBoundaryTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        ScriptedTransferNotifications::bind();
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
        /** @var object{pid:int} $backend */
        $backend = DB::selectOne('SELECT pg_backend_pid() AS pid');
        $primaryPid = $backend->pid;
        $observer = $this->observer();
        $beforePid = (int) $this->scalar($observer, 'SELECT pg_backend_pid()');

        DB::beginTransaction();
        try {
            app(TenantContext::class)->runFor(new TenantKey('school', $fixture['b']['school']->id), fn () => app(TransferProcess::class)->fire(
                edge: 'transfer.complete',
                transferId: $fixture['id'],
                payload: [],
                actorId: $fixture['b']['actor']->id,
            ));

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
        $afterPid = (int) $this->scalar($afterObserver, 'SELECT pg_backend_pid()');
        $after = $this->transferRow(connection: $afterObserver, transferId: $fixture['id']);
        self::assertSame('completed', $after['status']);
        self::assertNotNull($after['completed_at']);
        self::assertSame(1, $this->completedEventCount(connection: $afterObserver, transferId: $fixture['id']));
        self::assertSame('left', $this->schoolEnrollmentStatus(connection: $afterObserver, enrollmentId: $fixture['enrollment']->enrollmentId));

        self::assertNotSame($primaryPid, $beforePid);
        self::assertNotSame($beforePid, $afterPid);
    }

    public function test_late_completion_failure_rolls_back_state_and_outbox(): void
    {
        $fixture = $this->transferFixture();
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['a']['school']->id), fn () => EnrollmentFixture::run(
            operation: fn () => StudentEnrollment::query()
                ->whereKey($fixture['enrollment']->classEnrollmentId)
                ->update(['enrolled_at' => '2026-09-16']),
        ));
        $this->accept($fixture);

        try {
            app(TenantContext::class)->runFor(new TenantKey('school', $fixture['b']['school']->id), fn () => app(TransferProcess::class)->fire(
                edge: 'transfer.complete',
                transferId: $fixture['id'],
                payload: [],
                actorId: $fixture['b']['actor']->id,
            ));
            self::fail('The late class closure must reject completion.');
        } catch (LogicException) {
            self::assertSame(0, DB::transactionLevel());
        }

        $observer = $this->observer();
        $row = $this->transferRow(connection: $observer, transferId: $fixture['id']);
        self::assertSame('approved', $row['status']);
        self::assertNull($row['completed_at']);
        self::assertSame(0, $this->completedEventCount(connection: $observer, transferId: $fixture['id']));
        self::assertSame('active', $this->schoolEnrollmentStatus(connection: $observer, enrollmentId: $fixture['enrollment']->enrollmentId));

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
        $connection = config('database.connections.'.config('database.default'));
        $observer = new PDO(
            dsn: "pgsql:host={$connection['host']};port={$connection['port']};dbname={$connection['database']}",
            username: $connection['username'],
            password: $connection['password'],
            options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
        );
        // C1.1: the observer reads the school service schema like the runtime connection.
        /** @var object{search_path:string} $path */
        $path = DB::selectOne('SHOW search_path');
        $observer->exec('SET search_path TO '.$path->search_path);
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
        $statement = $connection->prepare("SELECT count(*) FROM carrier_outbox WHERE name = 'contingent.transfer.completed' AND payload->>'transfer_id' = :id");
        $statement->execute(['id' => $transferId]);

        return (int) $statement->fetchColumn();
    }

    private function schoolEnrollmentStatus(PDO $connection, string $enrollmentId): string
    {
        $statement = $connection->prepare('SELECT status FROM idt_school_enrollments WHERE id = :id');
        $statement->execute(['id' => $enrollmentId]);

        return (string) $statement->fetchColumn();
    }
}
