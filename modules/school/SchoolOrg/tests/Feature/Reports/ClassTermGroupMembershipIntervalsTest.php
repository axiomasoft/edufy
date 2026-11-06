<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Reports;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervals;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervalsReader;
use SchoolOrg\Contracts\ClassTermTeachingReader;
use SchoolOrg\Contracts\GroupMembershipIntervalsUnavailable;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\GroupMembershipAdmissionFixture;
use SchoolOrg\Tests\Support\GroupMembershipWorld;

final class ClassTermGroupMembershipIntervalsTest extends ServiceTestCase
{
    use CommittedDatabase;

    private GroupMembershipWorld $world;

    private GroupMembershipAdmissionFixture $admission;

    private string $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world = GroupMembershipWorld::create();
        $this->actor = (string) Str::uuid();
        $this->admission = new GroupMembershipAdmissionFixture;
        app()->instance(AttendanceGroupMembershipReadAdmission::class, $this->admission);
    }

    private function read(?string $expected = null, ?string $teaching = null, int $limit = 10000): ClassTermGroupMembershipIntervals
    {
        return $this->world->tenant(fn () => app(ClassTermGroupMembershipIntervalsReader::class)->read($this->world->context, $this->actor, $expected, $teaching, $limit));
    }

    public function test_half_open_dates_adjacent_returns_inactive_and_cross_class_candidates_are_retained(): void
    {
        $group = $this->world->group(['is_active' => false, 'kind' => 'language']);
        $first = $this->world->episode($group, ['joined_at' => '2025-08-01', 'left_at' => '2025-10-01']);
        $return = $this->world->episode($group, ['student_id' => $first->student_id, 'joined_at' => '2025-10-01']);
        $last = $this->world->episode($group, ['joined_at' => '2025-10-31', 'left_at' => '2025-11-01']);
        $this->world->episode($group, ['joined_at' => '2025-08-01', 'left_at' => '2025-09-01']);
        $this->world->episode($group, ['joined_at' => '2025-11-01']);
        $stream = $this->world->group(['class_id' => null, 'kind' => 'stream']);
        $cross = $this->world->episode($stream, ['student_id' => $first->student_id]);
        $sameKind = $this->world->group(['kind' => 'language']);
        $other = $this->world->episode($sameKind, ['student_id' => $first->student_id]);
        $one = $this->read();
        self::assertEqualsCanonicalizing([$first->id, $return->id, $last->id, $cross->id, $other->id], array_column($one->intervals, 'id'));
        self::assertSame($one->revision, $this->read($one->revision, $one->teaching->revision)->revision);
        self::assertSame('partial', $one->reportSource()['completeness']);
        self::assertNull($one->reportSource()['checkpoint']);
        self::assertSame(0, DB::transactionLevel());
        // Same exact owning teaching revision, with explicitly synthetic session admission for this comparison only.
        app()->instance(AttendanceSessionReadAdmission::class, new class implements AttendanceSessionReadAdmission
        {
            public function assertCurrent(string $actorId, ClassTermContext $context): void {}
        });
        self::assertSame($one->teaching->revision, $this->world->tenant(fn () => app(ClassTermTeachingReader::class)->read($this->world->context, $this->actor))->revision);
    }

    public function test_unrelated_classes_years_and_tenants_do_not_enter_inventory(): void
    {
        $otherClass = $this->world->tenant(fn () => SchoolClass::factory()->create(['school_id' => $this->world->context->selection->schoolId, 'academic_year_id' => $this->world->context->selection->academicYearId]));
        $this->world->episode($this->world->group(['class_id' => $otherClass->id]));
        $year = $this->world->tenant(fn () => AcademicYear::factory()->create(['school_id' => $this->world->context->selection->schoolId]));
        $this->world->episode($this->world->group(['class_id' => null, 'academic_year_id' => $year->id]));
        $foreign = GroupMembershipWorld::create();
        $foreign->episode($foreign->group());
        self::assertSame([], $this->read()->intervals);
    }

    public static function mutations(): array
    {
        return [['insert'], ['correct'], ['delete'], ['group_delete'], ['group_correct']];
    }

    #[DataProvider('mutations')]
    public function test_fresh_exact_reuse_detects_insert_correction_delete_and_group_dependencies(string $mutation): void
    {
        $group = $this->world->group();
        $row = $this->world->episode($group);
        $one = $this->read();
        $this->world->tenant(function () use ($mutation, $row, $group): void {
            match ($mutation) {
                'insert' => $this->world->episode($group),
                'correct' => ClassGroupMember::withoutTimestamps(fn () => ClassGroupMember::query()->whereKey($row->id)->update(['joined_at' => '2025-09-02'])),
                'delete' => ClassGroupMember::query()->whereKey($row->id)->delete(),
                'group_delete' => ClassGroup::query()->whereKey($group->id)->delete(),
                'group_correct' => ClassGroup::withoutTimestamps(fn () => ClassGroup::query()->whereKey($group->id)->update(['kind' => 'other'])),
            };
        });
        self::assertNotSame($one->revision, $this->read()->revision);
        $this->expectExceptionMessage('membership_changed');
        $this->read($one->revision);
    }

    public function test_expected_teaching_and_context_revisions_are_not_silently_replaced(): void
    {
        $this->world->group();
        $one = $this->read();
        $this->expectFailure(fn () => $this->read(teaching: 'stale-teaching'), 'membership_teaching_changed');
        $this->world->tenant(fn () => AcademicTerm::withoutTimestamps(fn () => AcademicTerm::query()->whereKey($this->world->context->selection->termId)->update(['name' => 'Corrected term'])));
        $this->expectExceptionMessage('context_changed');
        $this->read($one->revision);
    }

    public function test_teaching_correction_and_deletion_are_bound_even_without_membership_changes(): void
    {
        $group = $this->world->group();
        $this->world->episode($group);
        $subject = $this->world->tenant(function () use ($group): ClassSubject {
            $discipline = Discipline::factory()->create();

            return ClassSubject::factory()->create(['school_id' => $this->world->context->selection->schoolId, 'group_id' => $group->id, 'class_id' => null, 'discipline_id' => $discipline->id]);
        });
        $one = $this->read();
        $this->world->tenant(fn () => ClassSubject::withoutTimestamps(fn () => ClassSubject::query()->whereKey($subject->id)->update(['class_id' => $this->world->context->selection->classId, 'group_id' => null])));
        $two = $this->read();
        self::assertSame($one->intervals, $two->intervals);
        self::assertNotSame($one->revision, $two->revision);
        $this->expectFailure(fn () => $this->read(teaching: $one->teaching->revision), 'membership_teaching_changed');
        $this->world->tenant(fn () => ClassSubject::query()->whereKey($subject->id)->delete());
        self::assertNotSame($two->revision, $this->read()->revision);
    }

    public function test_selected_group_with_wrong_year_is_integrity_refusal(): void
    {
        $year = $this->world->tenant(fn () => AcademicYear::factory()->create(['school_id' => $this->world->context->selection->schoolId]));
        $this->world->group(['academic_year_id' => $year->id]);
        $this->expectExceptionMessage('group_year_mismatch');
        $this->read();
    }

    public function test_membership_and_combined_group_limits_refuse_truncation(): void
    {
        $group = $this->world->group();
        $this->world->episode($group);
        $this->world->episode($group);
        $this->expectFailure(fn () => $this->read(limit: 1), 'membership_scan_limit');
        $this->world->group(['class_id' => null]);
        $this->expectFailure(fn () => $this->read(limit: 1), 'teaching_scan_limit');
        foreach ([0, 10001] as $limit) {
            try {
                $this->read(limit: $limit);
                self::fail('Unbounded input accepted.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_default_denial_precedes_sensitive_sql_and_other_grants_cannot_open_memberships(): void
    {
        // Explicit positive fixtures for other purposes still provide no membership admission.
        app()->instance(AttendanceSessionReadAdmission::class, new class implements AttendanceSessionReadAdmission
        {
            public function assertCurrent(string $actorId, ClassTermContext $context): void {}
        });
        app()->instance(AttendanceRosterReadAdmission::class, new class implements AttendanceRosterReadAdmission
        {
            public function assertCurrent(string $actorId, ClassTermContext $context): void {}
        });
        app()->forgetInstance(AttendanceGroupMembershipReadAdmission::class);
        $sensitive = [];
        DB::listen(function (QueryExecuted $query) use (&$sensitive): void {
            if (str_contains($query->sql, 'org_class_group') || str_contains($query->sql, 'idt_class_subjects')) {
                $sensitive[] = $query->sql;
            }
        });
        $this->expectFailure(fn () => $this->read(), 'report_group_membership_read_admission_unavailable');
        self::assertSame([], $sensitive);
    }

    public function test_explicit_tenant_and_own_transaction_are_required(): void
    {
        $reader = app(ClassTermGroupMembershipIntervalsReader::class);
        app(TenantContext::class)->clear();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        foreach ([TenantKey::platform(), new TenantKey('school', (string) Str::uuid())] as $key) {
            try {
                app(TenantContext::class)->runFor($key, fn () => $reader->read($this->world->context, $this->actor));
                self::fail('Foreign tenant accepted.');
            } catch (LogicException) {
                self::assertSame([], $queries);
            }
        }
        $this->expectException(LogicException::class);
        DB::transaction(fn () => $this->read());
    }

    public function test_invalid_actor_is_refused_before_sql(): void
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        try {
            $this->world->tenant(fn () => app(ClassTermGroupMembershipIntervalsReader::class)->read($this->world->context, 'body-actor'));
            self::fail('Noncanonical actor accepted.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $queries);
            self::assertSame([], $this->admission->calls);
        }
    }

    public function test_revocation_during_final_teaching_recheck_prevents_disclosure(): void
    {
        $this->world->episode($this->world->group());
        $membershipRead = false;
        DB::listen(function (QueryExecuted $query) use (&$membershipRead): void {
            if (str_contains($query->sql, 'from "org_class_group_members"')) {
                $membershipRead = true;
            }
            if ($membershipRead && str_contains($query->sql, 'from "org_class_groups"')) {
                $this->admission->allowed = false;
            }
        });
        $this->expectExceptionMessage('fixture_group_membership_denied');
        $this->read();
    }

    public function test_revocation_after_membership_sql_prevents_disclosure(): void
    {
        $this->world->episode($this->world->group());
        DB::listen(function (QueryExecuted $query): void {
            if (str_contains($query->sql, 'from "org_class_group_members"')) {
                $this->admission->allowed = false;
            }
        });
        $this->expectExceptionMessage('fixture_group_membership_denied');
        $this->read();
    }

    public static function concurrentChanges(): array
    {
        return [['membership'], ['group'], ['context']];
    }

    #[DataProvider('concurrentChanges')]
    public function test_concurrent_commits_preserve_member_snapshot_and_refuse_changed_dependencies(string $change): void
    {
        $group = $this->world->group();
        $row = $this->world->episode($group);
        $before = $this->read();
        config()->set('database.connections.membership_writer', config('database.connections.'.config('database.default')));
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $change, $row, $group): void {
            if ($changed || $query->connectionName === 'membership_writer' || ! str_contains($query->sql, 'from "org_class_group_members"')) {
                return;
            }
            $changed = true;
            self::assertSame('repeatable read', DB::selectOne('SHOW transaction_isolation')->transaction_isolation);
            self::assertSame('on', DB::selectOne('SHOW transaction_read_only')->transaction_read_only);
            $this->world->tenant(function () use ($change, $row, $group): void {
                match ($change) {
                    'membership' => ClassGroupMember::on('membership_writer')->whereKey($row->id)->update(['left_at' => '2025-10-01']),
                    'group' => ClassGroup::on('membership_writer')->whereKey($group->id)->update(['kind' => 'other']),
                    'context' => AcademicTerm::on('membership_writer')->whereKey($this->world->context->selection->termId)->update(['name' => 'Concurrent correction']),
                };
            });
        });
        if ($change === 'membership') {
            $coherent = $this->read($before->revision);
            self::assertTrue($changed);
            self::assertSame($before->revision, $coherent->revision);
            self::assertNull($coherent->intervals[0]['left_at']);
            self::assertNotSame($before->revision, $this->read()->revision);
        } else {
            $this->expectFailure(fn () => $this->read(), $change === 'group' ? 'membership_teaching_changed' : 'context_changed');
            self::assertTrue($changed);
        }
    }

    public function test_actual_pg_overlap_constraint_and_sql_error_sanitization(): void
    {
        $group = $this->world->group();
        $row = $this->world->episode($group);
        try {
            $this->world->episode($group, ['student_id' => $row->student_id, 'left_at' => '2025-10-01']);
            self::fail('Overlapping pair accepted by PostgreSQL.');
        } catch (QueryException $error) {
            self::assertSame('23P01', $error->errorInfo[0]);
        }
        DB::statement('ALTER TABLE org_class_group_members RENAME TO org_class_group_members_fixture_missing');
        try {
            $this->read();
            self::fail('Missing source returned success.');
        } catch (GroupMembershipIntervalsUnavailable $error) {
            self::assertSame('membership_source_unavailable', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString($row->student_id, (string) $error);
        } finally {
            DB::statement('ALTER TABLE org_class_group_members_fixture_missing RENAME TO org_class_group_members');
        }
    }

    private function expectFailure(callable $work, string $message): void
    {
        try {
            $work();
            self::fail('Expected refusal: '.$message);
        } catch (\DomainException|GroupMembershipIntervalsUnavailable $error) {
            self::assertSame($message, $error->getMessage());
        }
    }
}
