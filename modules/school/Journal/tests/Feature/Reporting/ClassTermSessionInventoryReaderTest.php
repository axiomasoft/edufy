<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Journal\Domain\Models\ClassSession;
use Journal\Infrastructure\Reporting\ClassTermSessionInventoryEloquentReader;
use Journal\Tests\Support\SessionAdmissionFixture;
use Journal\Tests\Support\SessionInventoryWorld;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Application\Reports\UnavailableAttendanceSessionReadAdmission;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermSessionInventory;
use SchoolOrg\Contracts\ClassTermSessionInventoryReader;
use SchoolOrg\Contracts\SessionInventoryUnavailable;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\SchoolClass;

final class ClassTermSessionInventoryReaderTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const ACTOR = '019a0000-0000-7000-8000-000000000099';

    private SessionInventoryWorld $world;

    private SessionAdmissionFixture $admission;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world = SessionInventoryWorld::create();
        $this->admission = new SessionAdmissionFixture;
        app()->instance(AttendanceSessionReadAdmission::class, $this->admission);
    }

    public function test_binding_exact_reuse_actual_states_and_term_date_boundaries(): void
    {
        self::assertInstanceOf(ClassTermSessionInventoryEloquentReader::class, app(ClassTermSessionInventoryReader::class));
        foreach (['planned', 'held', 'cancelled'] as $status) {
            $this->world->session(values: ['status' => $status]);
        }
        $this->world->session(values: ['date' => '2025-09-01']);
        $this->world->session(values: ['date' => '2025-10-31']);
        $this->world->session(values: ['date' => '2025-08-31']);
        $this->world->session(values: ['date' => '2025-11-01']);
        $one = $this->read();
        self::assertCount(5, $one->sessions);
        self::assertSame($one->revision, $this->read($one->revision)->revision);
        $states = array_unique(array_column($one->sessions, 'status'));
        sort($states);
        self::assertSame(['cancelled', 'held', 'planned'], $states);
        self::assertSame('partial', $one->reportSource()['completeness']);
        self::assertNull($one->reportSource()['checkpoint']);
        self::assertSame(0, DB::transactionLevel());
    }

    public function test_empty_inventory_does_not_claim_closure_or_cancel_missing_plans(): void
    {
        $one = $this->read();
        self::assertSame([], $one->sessions);
        self::assertSame('partial', $one->reportSource()['completeness']);
        self::assertNotEmpty($one->reportSource()['coverage']['gaps']);
        self::assertNull($one->reportSource()['checkpoint']);
    }

    public function test_subgroup_and_unresolved_stream_use_actual_structural_contract_without_active_filter(): void
    {
        $subgroup = $this->world->group();
        $stream = $this->world->group(true);
        $sub = $this->world->session($this->world->subject($subgroup));
        $unresolved = $this->world->session($this->world->subject($stream));
        $one = $this->read();
        self::assertSame([$sub->id], array_column($one->sessions, 'id'));
        self::assertSame('class_group', $one->sessions[0]['applicability']);
        self::assertSame([$unresolved->id], array_column($one->unresolvedSessions, 'id'));
        self::assertSame('unresolved_cross_class_group', $one->unresolvedSessions[0]['applicability']);
    }

    public function test_other_class_year_and_foreign_tenant_rows_are_not_attributed(): void
    {
        $this->world->tenant(function (): void {
            $year = AcademicYear::factory()->create(['school_id' => $this->world->context->selection->schoolId]);
            $class = SchoolClass::factory()->create(['school_id' => $this->world->context->selection->schoolId, 'academic_year_id' => $year->id]);
            $subject = ClassSubject::factory()->create(['discipline_id' => Discipline::factory()->create()->id, 'school_id' => $this->world->context->selection->schoolId, 'class_id' => $class->id, 'group_id' => null]);
            $this->world->session($subject);
            $this->world->session($this->world->subject($this->world->group(true, $year->id)));
        });
        $foreign = SessionInventoryWorld::create();
        $foreign->session();
        self::assertSame([], $this->read()->sessions);
        self::assertSame([], $this->read()->unresolvedSessions);
        self::assertCount(0, $this->read()->dependencies);
    }

    public function test_real_default_denies_before_any_teaching_or_journal_sql_and_roster_grant_cannot_open_it(): void
    {
        app()->instance(AttendanceSessionReadAdmission::class, new UnavailableAttendanceSessionReadAdmission);
        $rosterOnly = new class implements AttendanceRosterReadAdmission
        {
            public function assertCurrent(string $actorId, ClassTermContext $context): void {}
        };
        app()->instance(AttendanceRosterReadAdmission::class, $rosterOnly);
        $rosterOnly->assertCurrent(self::ACTOR, $this->world->context);
        $sensitive = [];
        DB::listen(function (QueryExecuted $q) use (&$sensitive): void {
            if (preg_match('/from "(jrn_class_sessions|idt_class_subjects|org_class_groups)"/', $q->sql)) {
                $sensitive[] = $q->sql;
            }
        });
        $this->failure(fn () => $this->read(), 'report_session_read_admission_unavailable');
        self::assertSame([], $sensitive);
    }

    public function test_explicit_tenant_is_required_before_sql(): void
    {
        $queries = [];
        DB::listen(function (QueryExecuted $q) use (&$queries): void {
            $queries[] = $q->sql;
        });
        try {
            app(TenantContext::class)->runFor(new TenantKey('school', '019a0000-0000-7000-8000-000000000088'), fn () => app(ClassTermSessionInventoryReader::class)->read($this->world->context, self::ACTOR));
            self::fail('Expected tenant refusal');
        } catch (\LogicException $error) {
            self::assertNotEmpty($error->getMessage());
        }
        self::assertSame([], $queries);
    }

    public function test_ambient_transaction_is_refused(): void
    {
        $this->expectExceptionMessage('Session snapshot requires its own PostgreSQL transaction.');
        DB::transaction(fn () => $this->read());
    }

    public function test_subject_session_audience_mismatch_is_an_integrity_refusal(): void
    {
        $row = $this->world->session();
        $group = $this->world->group();
        $this->world->tenant(fn () => ClassSession::query()->whereKey($row->id)->update(['class_id' => null, 'group_id' => $group->id]));
        $this->failure(fn () => $this->read(), 'session_teaching_mismatch');
    }

    public function test_selected_subgroup_year_mismatch_is_not_silently_excluded(): void
    {
        $year = $this->world->tenant(fn () => AcademicYear::factory()->create(['school_id' => $this->world->context->selection->schoolId]));
        $this->world->group(year: $year->id);
        $this->failure(fn () => $this->read(), 'group_year_mismatch');
    }

    public static function mutations(): array
    {
        return [['insert'], ['correct'], ['delete'], ['move_out'], ['teaching']];
    }

    #[DataProvider('mutations')]
    public function test_fresh_exact_reuse_detects_insert_correction_delete_and_dependency_change_without_updated_at(string $mutation): void
    {
        $row = $this->world->session();
        $one = $this->read();
        $this->world->tenant(function () use ($row, $mutation): void {
            match ($mutation) {
                'insert' => $this->world->session(),
                'correct' => ClassSession::withoutTimestamps(fn () => ClassSession::query()->whereKey($row->id)->update(['status' => 'cancelled'])),
                'delete' => ClassSession::query()->whereKey($row->id)->delete(),
                'move_out' => ClassSession::withoutTimestamps(fn () => ClassSession::query()->whereKey($row->id)->update(['date' => '2025-11-01'])),
                'teaching' => ClassSubject::query()->whereKey($row->class_subject_id)->update(['updated_at' => '2026-01-01T00:00:00Z']),
            };
        });
        self::assertNotSame($one->revision, $this->read()->revision);
        $this->failure(fn () => $this->read($one->revision), 'session_inventory_changed');
    }

    public function test_bound_scans_refuse_instead_of_returning_truncated_inventory_or_teachings(): void
    {
        $subject = $this->world->subject();
        $this->world->session($subject);
        $this->world->session($subject, ['date' => '2025-09-06']);
        $this->failure(fn () => $this->read(limit: 1), 'session_scan_limit');
        $this->world->subject();
        $this->failure(fn () => $this->read(limit: 1), 'teaching_scan_limit');
    }

    public function test_deny_after_sensitive_sql_does_not_disclose_a_previous_positive(): void
    {
        $this->world->session();
        $this->read();
        DB::listen(function (QueryExecuted $q): void {
            if (str_contains($q->sql, 'from "jrn_class_sessions"')) {
                $this->admission->denied = true;
            }
        });
        $this->failure(fn () => $this->read(), 'fixture_session_authority_denied');
        self::assertSame(0, DB::transactionLevel());
    }

    public function test_committed_mutation_after_snapshot_start_preserves_generation_then_invalidates_reuse(): void
    {
        $row = $this->world->session();
        $one = $this->read();
        config()->set('database.connections.inventory_writer', config('database.connections.'.config('database.default')));
        $changed = false;
        DB::listen(function (QueryExecuted $q) use (&$changed, $row): void {
            if ($changed || $q->connectionName === 'inventory_writer' || $q->sql !== 'SELECT statement_timestamp() AS observed_at' || DB::transactionLevel() !== 1) {
                return;
            }
            // Distinguish Journal snapshot from the bracketed context/teaching snapshots.
            // Mutation on first clock is still before Journal; wait until teaching's two admission checks completed.
            if ($this->admission->calls !== 3) {
                return;
            }
            $changed = true;
            self::assertSame('repeatable read', DB::selectOne('SHOW transaction_isolation')->transaction_isolation);
            self::assertSame('on', DB::selectOne('SHOW transaction_read_only')->transaction_read_only);
            $this->world->tenant(fn () => ClassSession::on('inventory_writer')->whereKey($row->id)->update(['status' => 'cancelled']));
        });
        $this->admission->calls = 0;
        $same = $this->read();
        self::assertTrue($changed);
        self::assertSame($one->revision, $same->revision);
        self::assertSame('held', $same->sessions[0]['status']);
        self::assertSame('cancelled', $this->read()->sessions[0]['status']);
        $this->failure(fn () => $this->read($one->revision), 'session_inventory_changed');
    }

    public static function dependencies(): array
    {
        return [['class'], ['group']];
    }

    #[DataProvider('dependencies')]
    public function test_dependency_change_during_collection_refuses_disclosure(string $dependency): void
    {
        $group = $this->world->group();
        $this->world->session($this->world->subject($group));
        config()->set('database.connections.inventory_writer', config('database.connections.'.config('database.default')));
        $changed = false;
        DB::listen(function (QueryExecuted $q) use (&$changed, $group, $dependency): void {
            if ($changed || $q->connectionName === 'inventory_writer' || ! str_contains($q->sql, 'from "jrn_class_sessions"')) {
                return;
            }
            $changed = true;
            $this->world->tenant(fn () => $dependency === 'class'
                ? SchoolClass::on('inventory_writer')->whereKey($this->world->context->selection->classId)->update(['name' => 'Changed during inventory'])
                : ClassGroup::on('inventory_writer')->whereKey($group->id)->update(['is_active' => true]));
        });
        $this->failure(fn () => $this->read(), $dependency === 'class' ? 'context_changed' : 'teaching_changed');
        self::assertTrue($changed);
    }

    public function test_real_pg_failure_has_no_sql_bindings_or_cached_fallback(): void
    {
        $this->world->session();
        $this->read();
        DB::statement('ALTER TABLE jrn_class_sessions RENAME TO inventory_failure_fixture');
        try {
            try {
                $this->read();
                self::fail('Expected failure');
            } catch (SessionInventoryUnavailable $error) {
                self::assertSame('session_source_unavailable', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        } finally {
            DB::statement('ALTER TABLE inventory_failure_fixture RENAME TO jrn_class_sessions');
        }
    }

    public function test_inventory_never_reads_attendance_or_creates_reporting_checkpoint(): void
    {
        $this->world->session();
        $forbidden = [];
        DB::listen(function (QueryExecuted $q) use (&$forbidden): void {
            if (str_contains($q->sql, 'jrn_attendance') || str_contains($q->sql, 'jrn_reporting_source_observations')) {
                $forbidden[] = $q->sql;
            }
        });
        $result = $this->read();
        self::assertSame([], $forbidden);
        self::assertNull($result->reportSource()['checkpoint']);
    }

    public function test_missing_selected_context_cannot_reuse_inventory(): void
    {
        $this->world->session();
        $one = $this->read();
        $this->world->tenant(fn () => AcademicTerm::query()->whereKey($this->world->context->selection->termId)->delete());
        try {
            $this->read($one->revision);
            self::fail('Expected missing context refusal');
        } catch (\DomainException $error) {
            self::assertNotEmpty($error->getMessage());
        }
    }

    public function test_group_collection_bound_is_combined_across_class_groups_and_streams(): void
    {
        $this->world->group();
        $this->world->group(true);
        $this->failure(fn () => $this->read(limit: 1), 'teaching_scan_limit');
    }

    public function test_postgresql_enforces_session_slot_ambiguity_and_snapshot_does_not_duplicate_query_overlap(): void
    {
        $subject = $this->world->subject();
        $this->world->session($subject);
        try {
            $this->world->session($subject);
            self::fail('Expected PG duplicate slot rejection');
        } catch (QueryException $error) {
            self::assertSame('23505', $error->getCode());
        }
        self::assertCount(1, $this->read()->sessions);
        self::assertCount(1, $this->read()->dependencies);
    }

    private function read(?string $expected = null, int $limit = 10000): ClassTermSessionInventory
    {
        return $this->world->tenant(fn () => app(ClassTermSessionInventoryReader::class)->read($this->world->context, self::ACTOR, $expected, $limit));
    }

    private function failure(callable $work, string $message): void
    {
        try {
            $work();
        } catch (\Throwable $error) {
            self::assertSame($message, $error->getMessage());

            return;
        }
        self::fail('Expected source refusal.');
    }
}
