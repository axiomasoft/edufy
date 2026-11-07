<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Reports;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\AttendanceSourceFrontierUnavailable;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\SchoolOrgAttendanceSourceFrontierReader;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Infrastructure\Reporting\SchoolOrgAttendanceSourceFrontierEloquentReader;
use SchoolOrg\Tests\Support\GroupMembershipAdmissionFixture;
use SchoolOrg\Tests\Support\GroupMembershipWorld;
use SchoolOrg\Tests\Support\SyntheticAttendanceSourceFrontierWitness;

final class AttendanceSourceFrontierTest extends ServiceTestCase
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

    public function test_default_production_binding_returns_partial_observation_and_refuses_qualified_read(): void
    {
        self::assertInstanceOf(
            SchoolOrgAttendanceSourceFrontierEloquentReader::class,
            app(SchoolOrgAttendanceSourceFrontierReader::class),
        );
        $group = $this->world->group(['kind' => 'language']);
        $this->world->episode($group, ['joined_at' => '2025-09-01']);

        $observed = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->observe($this->world->context, $this->actor));
        self::assertFalse($observed->isComplete());
        self::assertSame('partial', $observed->completeness);
        self::assertNull($observed->checkpoint);
        self::assertContains('group_membership_opening_baseline_and_change_frontier_missing', $observed->gaps);

        $this->expectException(AttendanceSourceFrontierUnavailable::class);
        $this->expectExceptionMessage('verified_historical_baseline_and_source_frontier_contract_unavailable');
        $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->readQualified($this->world->context, $this->actor));
    }

    public function test_default_admission_denies_before_sensitive_sql(): void
    {
        app()->forgetInstance(AttendanceGroupMembershipReadAdmission::class);
        $sensitive = [];
        DB::listen(function (QueryExecuted $query) use (&$sensitive): void {
            if (str_contains($query->sql, 'org_class_group') || str_contains($query->sql, 'idt_class_subjects')) {
                $sensitive[] = $query->sql;
            }
        });

        try {
            $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->observe($this->world->context, $this->actor));
            self::fail('Expected admission denial.');
        } catch (AttendanceSourceFrontierUnavailable $error) {
            self::assertSame('report_group_membership_read_admission_unavailable', $error->getMessage());
            self::assertSame([], $sensitive);
        }
    }

    public function test_synthetic_witness_detects_defaulted_join_backfill_and_cross_class_streams(): void
    {
        $group = $this->world->group(['kind' => 'language', 'is_active' => true]);
        $this->world->tenant(function () use ($group): void {
            ClassSubject::factory()->create([
                'school_id' => $this->world->context->selection->schoolId,
                'class_id' => null,
                'group_id' => $group->id,
                'discipline_id' => Discipline::factory()->create()->id,
            ]);
        });
        $backfill = $this->world->tenant(function () use ($group): ClassGroupMember {
            return ClassGroupMember::withoutTimestamps(fn () => ClassGroupMember::query()->create([
                'school_id' => $this->world->context->selection->schoolId,
                'group_id' => $group->id,
                'student_id' => (string) Str::uuid(),
                'joined_at' => '2025-09-15',
                'left_at' => null,
                'created_at' => '2025-09-15 09:00:00',
                'updated_at' => '2025-09-15 09:00:00',
            ]));
        });

        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $witness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context);
        app()->instance(AttendanceSourceFrontierContract::class, $witness);

        $unattested = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->observe($this->world->context, $this->actor));
        self::assertFalse($unattested->isComplete());
        self::assertContains('group_membership_defaulted_join_date_unverified', $unattested->gaps);

        $witness->attestedDefaultedJoinMemberIds = [$backfill->id];
        $qualified = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->readQualified($this->world->context, $this->actor));
        self::assertTrue($qualified->isComplete());
        self::assertNotNull($qualified->checkpoint);

        // Adding a cross-class stream group prevents class-scoped completeness.
        $this->world->group(['class_id' => null, 'kind' => 'stream']);
        $witness->attestedCut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $withStream = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->observe($this->world->context, $this->actor));
        self::assertFalse($withStream->isComplete());
        self::assertContains('cross_class_groups_are_candidates_not_class_eligibility', $withStream->gaps);
    }

    public static function invalidatingMutations(): array
    {
        return [['member_insert'], ['member_correct'], ['member_delete'], ['group_correct'], ['calendar_change']];
    }

    #[DataProvider('invalidatingMutations')]
    public function test_corrections_and_deletions_invalidate_qualified_frontier_and_capture_cut(string $mutation): void
    {
        $group = $this->world->group(['kind' => 'language', 'is_active' => true]);
        $member = $this->world->episode($group, ['joined_at' => '2025-09-01']);
        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $witness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context);
        app()->instance(AttendanceSourceFrontierContract::class, $witness);

        $qualified = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->readQualified($this->world->context, $this->actor));
        self::assertTrue($qualified->isComplete());
        $witness->expectedMembershipRevision = $qualified->sourceRevision;
        $witness->expectedTeachingRevision = (string) $qualified->evidence['teaching_revision'];

        $this->world->tenant(function () use ($mutation, $group, $member): void {
            match ($mutation) {
                'member_insert' => $this->world->episode($group, ['joined_at' => '2025-09-01']),
                'member_correct' => ClassGroupMember::withoutTimestamps(fn () => ClassGroupMember::query()->whereKey($member->id)->update(['left_at' => '2025-10-10'])),
                'member_delete' => ClassGroupMember::query()->whereKey($member->id)->delete(),
                'group_correct' => ClassGroup::withoutTimestamps(fn () => ClassGroup::query()->whereKey($group->id)->update(['kind' => 'profile'])),
                'calendar_change' => CalendarDay::withoutEvents(fn () => CalendarDay::factory()->create([
                    'school_id' => $this->world->context->selection->schoolId,
                    'academic_year_id' => $this->world->context->selection->academicYearId,
                    'date' => '2025-09-10',
                    'day_type' => 'holiday',
                ])),
            };
        });

        $currentContext = $this->world->tenant(fn () => app(ClassTermContextReader::class)->read($this->world->context->selection));
        $after = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->observe($currentContext, $this->actor));
        self::assertFalse($after->isComplete());
        self::assertSame('stale', $after->validity);
        self::assertNotSame($qualified->revision, $after->revision);

        $this->expectException(AttendanceSourceFrontierUnavailable::class);
        $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->readQualified($currentContext, $this->actor));
    }
}
