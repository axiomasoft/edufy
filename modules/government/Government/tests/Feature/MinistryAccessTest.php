<?php

declare(strict_types=1);

namespace Government\Tests\Feature;

use AzGuard\Contracts\PermissionResolverInterface;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Government\Application\Ministry\MinistryContextRunner;
use Government\Application\Ministry\MinistrySchoolDashboardReader;
use Government\Authorization\GovPermission;
use Government\Authorization\GovPermissionCatalog;
use Government\Authorization\MinistryContextualRoleGrantSource;
use Government\Authorization\MinistryOfficialRole;
use Government\Contracts\MinistryJurisdiction;
use Government\Contracts\MinistrySeeLevel;
use Government\Contracts\MinistryVisibilityTarget;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Ministry\Actions\RevokeMinistryMembership;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Reporting\Services\ContingentSnapshotExporter;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Authorization\MembershipRoleSource;
use Identity\Infrastructure\Authorization\SchoolAdminRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Domain\Models\AuditLog;
use RuntimeException;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class MinistryAccessTest extends TestCase
{
    use DatabaseMigrations;

    private Ministry $ministry;

    private Ministry $otherMinistry;

    private User $official;

    private School $school;

    private TenantContext $tenant;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ministry = Ministry::factory()->create();
        $this->otherMinistry = Ministry::factory()->create();
        $this->official = User::factory()->create();
        $this->school = School::factory()->create();
        $this->tenant = app(TenantContext::class);
        $actor = User::factory()->create();
        $this->reviewer = User::factory()->create(['is_platform_admin' => true]);

        $this->tenant->runForSchool(
            schoolId: $this->school->id,
            operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
                schoolId: $this->school->id,
                newMinistryId: $this->ministry->id,
                actorId: $actor->id,
                effectiveFrom: '2026-01-01',
            ),
        );

        MinistryStaff::factory()->create(['user_id' => $this->official->id, 'ministry_id' => $this->ministry->id]);
    }

    public function test_official_sees_dashboard_for_school_in_jurisdiction(): void
    {
        $this->tenant->runForSchool(
            schoolId: $this->school->id,
            operation: fn () => GovMinistrySchoolStatsDaily::factory()->create([
                'ministry_id' => $this->ministry->id,
                'school_id' => $this->school->id,
                'students_active_count' => 120,
                'attendance_rate' => 0.91,
                'avg_mark' => 4.2,
            ]),
        );

        $payload = app(MinistrySchoolDashboardReader::class)->read(
            officialUserId: $this->official->id,
            ministryId: $this->ministry->id,
            schoolId: $this->school->id,
        );

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('students_active_count', $payload);
        $this->assertArrayHasKey('attendance_rate', $payload);
        expect($payload)->not->toBeNull()
            ->and($payload['students_active_count'])->toBe(120)
            ->and($payload['attendance_rate'])->toBe(0.91);
    }

    public function test_official_gets_none_for_school_outside_jurisdiction_including_aggregate_existence(): void
    {
        $this->mock(AuditPort::class)->shouldNotReceive('sensitiveRead');
        $foreignSchool = School::factory()->create();
        $actor = User::factory()->create();
        $this->tenant->runForSchool(
            schoolId: $foreignSchool->id,
            operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
                schoolId: $foreignSchool->id,
                newMinistryId: $this->otherMinistry->id,
                actorId: $actor->id,
                effectiveFrom: '2026-01-01',
            ),
        );
        $this->tenant->runForSchool(
            schoolId: $foreignSchool->id,
            operation: fn () => GovMinistrySchoolStatsDaily::factory()->create([
                'ministry_id' => $this->otherMinistry->id,
                'school_id' => $foreignSchool->id,
                'students_active_count' => 200,
            ]),
        );

        $payload = app(MinistrySchoolDashboardReader::class)->read(
            officialUserId: $this->official->id,
            ministryId: $this->ministry->id,
            schoolId: $foreignSchool->id,
        );

        expect($payload)->toBeNull();
    }

    public function test_audits_the_ministry_actor_and_scope_before_reading_dashboard_statistics(): void
    {
        $this->tenant->runForSchool(
            schoolId: $this->school->id,
            operation: fn () => GovMinistrySchoolStatsDaily::factory()->create([
                'ministry_id' => $this->ministry->id,
                'school_id' => $this->school->id,
                'students_active_count' => 120,
            ]),
        );
        $observedRead = false;
        DB::listen(function (QueryExecuted $query) use (&$observedRead): void {
            if (! str_starts_with(strtolower($query->sql), 'select')
                || ! str_contains($query->sql, 'gov_ministry_school_stats_daily')) {
                return;
            }

            $observedRead = true;
            $record = AuditLog::query()->where('action', 'gov.school_dashboard.read')->sole();
            expect(DB::transactionLevel())->toBe(0)
                ->and($record->actor_id)->toBe($this->official->id)
                ->and($record->actor_role)->toBe('ministry_official')
                ->and($record->panel)->toBe('gov')
                ->and($record->school_id)->toBe($this->school->id)
                ->and($record->access_kind)->toBe('read')
                ->and($record->scope_type)->toBe('ministry')
                ->and($record->scope_id)->toBe($this->ministry->id)
                ->and($record->object_type)->toBe('gov_ministry_school_stats_daily')
                ->and($record->object_id)->toBe($this->school->id)
                ->and($record->payload)->toBeNull();
        });

        $payload = app(MinistrySchoolDashboardReader::class)->read(
            officialUserId: $this->official->id,
            ministryId: $this->ministry->id,
            schoolId: $this->school->id,
        );

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('students_active_count', $payload);
        expect($observedRead)->toBeTrue()
            ->and($payload['students_active_count'])->toBe(120);
    }

    public function test_does_not_read_dashboard_statistics_when_the_audit_port_fails(): void
    {
        $observedRead = false;
        DB::listen(function (QueryExecuted $query) use (&$observedRead): void {
            if (str_starts_with(strtolower($query->sql), 'select')
                && str_contains($query->sql, 'gov_ministry_school_stats_daily')) {
                $observedRead = true;
            }
        });
        $this->mock(AuditPort::class)
            ->shouldReceive('sensitiveRead')->once()
            ->andThrow(new RuntimeException('Read audit unavailable'));

        try {
            app(MinistrySchoolDashboardReader::class)->read(
                officialUserId: $this->official->id,
                ministryId: $this->ministry->id,
                schoolId: $this->school->id,
            );
            $this->fail('Dashboard must fail when read audit is unavailable.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBe('Read audit unavailable')
                ->and($observedRead)->toBeFalse();
        }
    }

    public function test_denies_an_actor_without_ministry_permission_before_audit_or_statistics(): void
    {
        $unauthorized = User::factory()->create();
        $this->mock(AuditPort::class)->shouldNotReceive('sensitiveRead');
        $observedRead = false;
        DB::listen(function (QueryExecuted $query) use (&$observedRead): void {
            if (str_starts_with(strtolower($query->sql), 'select')
                && str_contains($query->sql, 'gov_ministry_school_stats_daily')) {
                $observedRead = true;
            }
        });

        $payload = app(MinistrySchoolDashboardReader::class)->read(
            officialUserId: $unauthorized->id,
            ministryId: $this->ministry->id,
            schoolId: $this->school->id,
        );

        expect($payload)->toBeNull()->and($observedRead)->toBeFalse();
    }

    public function test_refuses_dashboard_reads_inside_an_outer_transaction(): void
    {
        $observedRead = false;
        DB::listen(function (QueryExecuted $query) use (&$observedRead): void {
            if (str_starts_with(strtolower($query->sql), 'select')
                && str_contains($query->sql, 'gov_ministry_school_stats_daily')) {
                $observedRead = true;
            }
        });
        DB::beginTransaction();
        try {
            app(MinistrySchoolDashboardReader::class)->read(
                officialUserId: $this->official->id,
                ministryId: $this->ministry->id,
                schoolId: $this->school->id,
            );
            $this->fail('Dashboard read audit must survive caller rollback.');
        } catch (LogicException $exception) {
            expect($exception->getMessage())->toContain('внешняя транзакция запрещена')
                ->and($observedRead)->toBeFalse();
        } finally {
            DB::rollBack();
        }
    }

    public function test_export_audits_actor_and_scope_before_query_and_filters_historical_foreign_ministry(): void
    {
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: function (): void {
            $year = AcademicYear::factory()->create(['school_id' => $this->school->id]);
            GovSchoolContingentSnapshot::query()->create(['students_by_grade' => [], 'payload' => [], 'payload_schema_version' => 'oo1-483-v2', 'school_id' => $this->school->id, 'ministry_id' => $this->ministry->id, 'academic_year_id' => $year->id, 'snapshot_date' => '2026-09-20', 'students_total' => 30, 'is_backfill' => false]);
            GovSchoolContingentSnapshot::query()->create(['students_by_grade' => [], 'payload' => [], 'payload_schema_version' => 'oo1-483-v2', 'school_id' => $this->school->id, 'ministry_id' => $this->otherMinistry->id, 'academic_year_id' => $year->id, 'snapshot_date' => '2026-09-21', 'students_total' => 900, 'is_backfill' => false]);
        });
        $queried = false;
        DB::listen(function (QueryExecuted $query) use (&$queried): void {
            if (! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'gov_school_contingent_snapshots')) {
                return;
            }
            $queried = true;
            $audit = AuditLog::query()->where('action', 'gov.contingent_snapshot.export')->sole();
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame($this->official->id, $audit->actor_id);
            $this->assertSame('ministry_official', $audit->actor_role);
            $this->assertSame('gov', $audit->panel);
            $this->assertSame('read', $audit->access_kind);
            $this->assertSame($this->school->id, $audit->school_id);
            $this->assertSame('ministry', $audit->scope_type);
            $this->assertSame($this->ministry->id, $audit->scope_id);
        });
        $rows = app(ContingentSnapshotExporter::class)->exportRows(schoolId: $this->school->id, officialUserId: $this->official->id, ministryId: $this->ministry->id);
        $this->assertTrue($queried);
        $this->assertCount(1, $rows);
        $this->assertSame(30, $rows[0]['students_total']);
    }

    public function test_export_denies_unauthorized_actor_or_foreign_jurisdiction_before_audit(): void
    {
        $this->mock(AuditPort::class)->shouldNotReceive('sensitiveRead');
        $outsider = User::factory()->create();
        foreach ([[$outsider->id, $this->ministry->id], [$this->official->id, $this->otherMinistry->id]] as [$actorId, $ministryId]) {
            try {
                app(ContingentSnapshotExporter::class)->exportRows(schoolId: $this->school->id, officialUserId: $actorId, ministryId: $ministryId);
                $this->fail('Unauthorized export returned data.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_export_does_not_query_snapshots_when_audit_fails(): void
    {
        $queried = false;
        DB::listen(function (QueryExecuted $query) use (&$queried): void {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'gov_school_contingent_snapshots')) {
                $queried = true;
            }
        });
        $this->mock(AuditPort::class)->shouldReceive('sensitiveRead')->once()->andThrow(new RuntimeException('Read audit unavailable'));
        try {
            app(ContingentSnapshotExporter::class)->exportRows(schoolId: $this->school->id, officialUserId: $this->official->id, ministryId: $this->ministry->id);
            $this->fail('Export returned data without audit.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Read audit unavailable', $exception->getMessage());
            $this->assertFalse($queried);
        }
    }

    public function test_official_sees_none_for_student_teacher_and_parent_personally(): void
    {
        $jurisdiction = app(MinistryJurisdiction::class);

        foreach ([
            MinistryVisibilityTarget::Student,
            MinistryVisibilityTarget::Teacher,
            MinistryVisibilityTarget::Parent,
        ] as $target) {
            expect($jurisdiction->seeLevel(target: $target, schoolInJurisdiction: true))
                ->toBe(MinistrySeeLevel::None);
        }
    }

    public function test_revoked_membership_does_not_resolve_role_immediately(): void
    {
        $membership = MinistryStaff::query()
            ->where('user_id', $this->official->id)
            ->where('ministry_id', $this->ministry->id)
            ->firstOrFail();

        app(TenantContext::class)->runPlatform(fn () => app(RevokeMinistryMembership::class)->execute(
            membership: $membership,
            actorId: $this->reviewer->id,
        ));

        app(MinistryContextRunner::class)->runForMinistry(
            userId: $this->official->id,
            ministryId: $this->ministry->id,
            operation: function (): void {
                $permissions = app(PermissionResolverInterface::class)
                    ->forUser(user: $this->official, panelId: 'gov')
                    ->keys();
                expect($permissions)->toBe([]);
            },
        );
    }

    public function test_role_permission_catalog_is_read_only_gov_view_subset(): void
    {
        $role = new MinistryOfficialRole;
        foreach ($role->permissions() as $permission) {
            $this->assertInstanceOf(GovPermission::class, $permission);
            $key = 'gov.'.$permission->value;
            expect(GovPermissionCatalog::isAllowedKey($key))->toBeTrue();
        }

        expect(GovPermissionCatalog::isAllowedKey('gov.schools.update'))->toBeFalse();
    }

    public function test_membership_resolver_honours_revoked_at_predicate(): void
    {
        $membership = MinistryStaff::factory()->create([
            'user_id' => User::factory()->create()->id,
            'ministry_id' => $this->ministry->id,
            'is_active' => false,
            'revoked_at' => now()->subDay()->toDateString(),
        ]);

        $source = app(MinistryContextualRoleGrantSource::class);
        expect($source->membershipGrantsRole(membership: $membership))->toBeFalse();
    }

    public function test_s_c_go_v_006_keeps_ministry_and_foreign_school_grants_separated_after_ministry_revoke(): void
    {
        $foreignSchool = School::factory()->create();
        $this->tenant->runForSchool(
            schoolId: $foreignSchool->id,
            operation: fn () => SchoolStaff::factory()->create([
                'school_id' => $foreignSchool->id,
                'user_id' => $this->official->id,
                'position' => 'admin',
            ]),
        );

        app(SchoolContextResolver::class)->runForSchool(
            userId: $this->official->id,
            schoolId: $foreignSchool->id,
            operation: function (): void {
                expect(app(MembershipRoleSource::class)->roles($this->official->id))->toBe([SchoolAdminRole::class])
                    ->and(app(PermissionResolverInterface::class)->forUser(user: $this->official, panelId: 'app')->keys())
                    ->toContain('app.contingent.transfer.manage')
                    ->and(app(PermissionResolverInterface::class)->forUser(user: $this->official, panelId: 'gov')->keys())
                    ->toBe([]);
            },
        );

        app(MinistryContextRunner::class)->runForMinistry(
            userId: $this->official->id,
            ministryId: $this->ministry->id,
            operation: function (): void {
                expect(app(PermissionResolverInterface::class)->forUser(user: $this->official, panelId: 'gov')->keys())
                    ->toContain('gov.schools.dashboard.view')
                    ->and(app(PermissionResolverInterface::class)->forUser(user: $this->official, panelId: 'app')->keys())
                    ->toBe([]);
            },
        );

        $membership = MinistryStaff::query()
            ->where('user_id', $this->official->id)
            ->where('ministry_id', $this->ministry->id)
            ->firstOrFail();
        $this->tenant->runPlatform(fn () => app(RevokeMinistryMembership::class)->execute(
            membership: $membership,
            actorId: $this->reviewer->id,
        ));

        app(MinistryContextRunner::class)->runForMinistry(
            userId: $this->official->id,
            ministryId: $this->ministry->id,
            operation: fn () => expect(app(PermissionResolverInterface::class)
                ->forUser(user: $this->official, panelId: 'gov')->keys())->toBe([]),
        );
        app(SchoolContextResolver::class)->runForSchool(
            userId: $this->official->id,
            schoolId: $foreignSchool->id,
            operation: fn () => expect(app(MembershipRoleSource::class)->roles($this->official->id))
                ->toBe([SchoolAdminRole::class]),
        );
    }
}
