<?php

declare(strict_types=1);

namespace Journal\Tests\Feature;

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Journal\Application\Finalization\FinalizeTerm;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\FinalizedStatement;
use Journal\Domain\Models\FinalizedStatementEntry;
use Journal\Domain\Models\Mark;
use Journal\Infrastructure\Lifecycle\JournalRowRetention;
use Journal\Tests\Feature\Marks\JournalFixture;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** @phpstan-type StatementFixture array{school: \SchoolOrg\Domain\Models\School, year: \SchoolOrg\Domain\Models\AcademicYear, class: \SchoolOrg\Domain\Models\SchoolClass, teacher: User, student: User, parent: User, scale: \Journal\Domain\Models\GradeScale, subject: \SchoolOrg\Domain\Models\ClassSubject, term: \SchoolOrg\Domain\Models\AcademicTerm, session: \Journal\Domain\Models\ClassSession, second: User, composition: non-empty-list<array{student_id:string,class_subject_id:string}>} */
final class FinalizedStatementTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    }

    public function test_captures_two_students_and_replays_only_the_identical_human_request(): void
    {
        $f = $this->fixture();
        JournalFixture::run($f, function () use ($f): void {
            $first = $this->finalize($f);
            $again = $this->finalize($f);
            $this->assertSame($first->id, $again->id);
            $this->assertSame(2, $first->entry_count);
            $this->assertSame($f['teacher']->id, $first->finalized_by);
            $this->assertSame('2026-09-14 10:00:00', $first->finalized_at->format('Y-m-d H:i:s'));
            $this->assertSame(['3', '5'], FinalizedStatementEntry::query()->where('statement_id', $first->id)->orderBy('value')->pluck('value')->all());
            $this->assertSame(2, Mark::query()->where('mark_kind', 'term')->count());
            $this->assertSame(2, DomainEventOutbox::query()->where('name', 'journal.term.finalized')->count());
            $this->expectException(JournalException::class);
            app(FinalizeTerm::class)->finalizeStatement(composition: [$f['composition'][0]], termId: $f['term']->id, actorId: $f['teacher']->id, idempotencyKey: 'statement-a', confirmed: true);
        });
    }

    public function test_correction_and_source_retention_preserve_the_original_composition_signer_and_values(): void
    {
        $f = $this->fixture();
        JournalFixture::run($f, function () use ($f): void {
            $statement = $this->finalize($f);
            $header = $statement->refresh()->getAttributes();
            $entries = FinalizedStatementEntry::query()->where('statement_id', $statement->id)->orderBy('student_id')->get();
            $before = $entries->map(fn ($entry) => $entry->getAttributes())->all();
            $markId = $entries->firstOrFail()->captured_mark_id;
            $corrected = app(FinalizeTerm::class)->correct(markId: $markId, value: '4', actorId: $f['teacher']->id);
            $revision = FinalizedStatement::query()->where('revises_statement_id', $statement->id)->firstOrFail();
            $this->assertSame(2, $revision->entry_count);
            $this->assertSame($header, $statement->refresh()->getAttributes());
            $this->assertSame($before, FinalizedStatementEntry::query()->where('statement_id', $statement->id)->orderBy('student_id')->get()->map(fn ($entry) => $entry->getAttributes())->all());
            $this->assertSame('4', FinalizedStatementEntry::query()->where('statement_id', $revision->id)->where('captured_mark_id', $corrected->id)->firstOrFail()->value);
            $this->travelTo(CarbonImmutable::parse('2032-09-15', 'UTC'));
            $result = app(JournalRowRetention::class)->purge(at: CarbonImmutable::now());
            // A correction is removed before its referenced original, if their timestamps tie.
            app(JournalRowRetention::class)->purge(at: CarbonImmutable::now());
            $this->assertGreaterThan(0, $result->purged);
            $this->assertSame(0, Mark::query()->count());
            $this->assertSame(2, FinalizedStatement::query()->count());
            $this->assertSame($header, $statement->refresh()->getAttributes());
            foreach (FinalizedStatementEntry::query()->where('statement_id', $statement->id)->orderBy('student_id')->get() as $i => $entry) {
                /** @var array<string,mixed> $expected */
                $expected = $before[$i];
                $expected['mark_id'] = null;
                $this->assertSame($expected, $entry->getAttributes());
            }
        });
    }

    public function test_sql_updates_deletes_and_late_composition_inserts_are_rejected(): void
    {
        $f = $this->fixture();
        JournalFixture::run($f, function () use ($f): void {
            $statement = $this->finalize($f);
            foreach ([$statement->getTable(), (new FinalizedStatementEntry)->getTable()] as $table) {
                foreach ([fn () => DB::table($table)->update(['school_id' => $f['school']->id]), fn () => DB::table($table)->delete()] as $write) {
                    try {
                        DB::transaction($write);
                        $this->fail('Immutable archive write accepted.');
                    } catch (\LogicException $exception) {
                        $this->assertNotSame('', $exception->getMessage());
                    }
                }
            }
            // PDO bypasses the application guard; PostgreSQL still enforces immutability.
            foreach (['DELETE FROM jrn_finalized_statements', 'UPDATE jrn_finalized_statements SET finalized_by = finalized_by', "UPDATE jrn_finalized_statement_entries SET value = '1'", 'DELETE FROM jrn_finalized_statement_entries'] as $sql) {
                try {
                    DB::connection()->getPdo()->exec($sql);
                    $this->fail('SQL archive mutation accepted.');
                } catch (\PDOException $exception) {
                    $this->assertStringContainsString('immutable', $exception->getMessage());
                }
            }
            $entry = FinalizedStatementEntry::query()->where('statement_id', $statement->id)->firstOrFail();
            $attributes = $entry->getAttributes();
            unset($attributes['id']);
            $this->expectException(QueryException::class);
            FinalizedStatementEntry::query()->create($attributes);
        });
    }

    public function test_archive_linkage_failure_rolls_back_marks_events_header_and_entries(): void
    {
        $f = $this->fixture();
        $archives = \Mockery::mock(ArchiveAttachments::class);
        $archives->shouldReceive('archive')->once()->andThrow(new \RuntimeException('archive-unavailable'));
        $this->app->instance(ArchiveAttachments::class, $archives);
        JournalFixture::run($f, function () use ($f): void {
            try {
                $this->finalize($f);
                $this->fail('Expected archive failure.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('archive-unavailable', $exception->getMessage());
            }
            $this->assertSame(0, Mark::query()->where('mark_kind', 'term')->count());
            $this->assertSame(0, FinalizedStatement::query()->count());
            $this->assertSame(0, FinalizedStatementEntry::query()->count());
            $this->assertSame(0, DomainEventOutbox::query()->where('name', 'journal.term.finalized')->count());
        });
    }

    public function test_foreign_tenant_and_non_human_or_unauthorized_finalization_are_denied(): void
    {
        $f = $this->fixture();
        JournalFixture::run($f, function () use ($f): void {
            foreach ([['actor' => $f['student']->id, 'confirmed' => true], ['actor' => $f['teacher']->id, 'confirmed' => false]] as $case) {
                try {
                    app(FinalizeTerm::class)->finalizeStatement(composition: $f['composition'], termId: $f['term']->id, actorId: $case['actor'], idempotencyKey: 'denied', confirmed: $case['confirmed']);
                    $this->fail('Unauthorized statement accepted.');
                } catch (JournalException) {
                    $this->assertSame(0, FinalizedStatement::query()->count());
                }
            }
        });
        $other = School::factory()->create();
        $this->expectException(JournalException::class);
        app(TenantContext::class)->runFor(new TenantKey('school', $other->id), fn () => $this->finalize($f));
    }

    public function test_concurrent_identical_requests_return_one_statement_and_one_set_of_marks(): void
    {
        $f = $this->fixture();
        $key = 'statement:'.$f['school']->id.':concurrent-statement';
        DB::select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$key]);
        $prefix = 'statement-'.bin2hex(random_bytes(5));
        $input = json_encode(['school_id' => $f['school']->id, 'term_id' => $f['term']->id, 'actor_id' => $f['teacher']->id, 'composition' => $f['composition']], JSON_THROW_ON_ERROR);
        $processes = [];
        try {
            foreach (['a', 'b'] as $slot) {
                $process = new Process([PHP_BINARY, dirname(base_path(), 2).'/modules/school/Journal/tests/Feature/Fixtures/finalize-statement-worker.php', $input, $prefix.$slot], base_path(), timeout: 30);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            do {
                DB::select('SELECT pg_stat_clear_snapshot()');
                $waiting = DB::select("SELECT pid FROM pg_stat_activity WHERE application_name IN (?, ?) AND wait_event_type = 'Lock'", [$prefix.'a', $prefix.'b']);
                if (count($waiting) === 2) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertCount(2, $waiting, implode("\n", array_map(fn ($p) => $p->getErrorOutput().$p->getOutput(), $processes)));
            DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                /** @var array{id:string,pid:int} $result */
                $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                $results[] = $result;
            }
            $this->assertSame($results[0]['id'], $results[1]['id']);
            $this->assertNotSame($results[0]['pid'], $results[1]['pid']);
            JournalFixture::run($f, function (): void {
                $this->assertSame(1, FinalizedStatement::query()->count());
                $this->assertSame(2, FinalizedStatementEntry::query()->count());
                $this->assertSame(2, Mark::query()->where('mark_kind', 'term')->count());
                $this->assertSame(2, DomainEventOutbox::query()->where('name', 'journal.term.finalized')->count());
            });
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }

    /** @return StatementFixture */
    private function fixture(): array
    {
        $f = JournalFixture::make();

        return JournalFixture::run($f, function () use ($f): array {
            $second = User::factory()->create();
            SchoolEnrollment::factory()->create(['school_id' => $f['school']->id, 'student_id' => $second->id, 'enrolled_at' => '2026-09-01']);
            StudentEnrollment::factory()->create(['school_id' => $f['school']->id, 'student_id' => $second->id, 'class_id' => $f['class']->id, 'enrolled_at' => '2026-09-01']);
            foreach ([[$f['student'], '3'], [$second, '5']] as [$student, $value]) {
                $studentFixture = [...$f, 'student' => $student];
                app(MarkWriter::class)->record(input: JournalFixture::input($studentFixture, $value), actorId: $f['teacher']->id);
            }

            return [...$f, 'second' => $second, 'composition' => [['student_id' => $f['student']->id, 'class_subject_id' => $f['subject']->id], ['student_id' => $second->id, 'class_subject_id' => $f['subject']->id]]];
        });
    }

    /** @param StatementFixture $f */
    private function finalize(array $f): FinalizedStatement
    {
        return app(FinalizeTerm::class)->finalizeStatement(composition: $f['composition'], termId: $f['term']->id, actorId: $f['teacher']->id, idempotencyKey: 'statement-a', confirmed: true);
    }
}
