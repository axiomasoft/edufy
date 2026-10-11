<?php

use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSchedule;
use Clubs\Domain\Models\ClubSession;
use Clubs\Domain\Models\ClubStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

it('creates the six club domain tables with their database constraints', function (): void {
    foreach (['org_clubs', 'org_club_staff', 'org_club_members', 'org_club_schedules', 'org_club_sessions', 'org_club_attendance'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $constraints = DB::table('pg_constraint')
        ->whereIn('conname', [
            'org_clubs_kind_domain',
            'org_club_members_status_domain',
            'org_club_members_parent_approval_sync',
            'org_club_schedules_no_overlap',
            'org_club_sessions_status_domain',
            'org_club_attendance_status_domain',
        ])
        ->pluck('conname')
        ->all();

    expect($constraints)->toHaveCount(6);
    expect(Schema::hasColumn('org_club_schedules', 'school_id'))->toBeTrue();
    expect(Schema::hasColumn('org_club_attendance', 'school_id'))->toBeTrue();
});

it('shows school clubs together with platform clubs, but never another school\'s clubs', function (): void {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $tenant = app(TenantContext::class);

    $platformClub = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create());
    $clubA = $tenant->runFor(new TenantKey('school', $schoolA->id), fn (): Club => Club::factory()->create(['school_id' => $schoolA->id]));
    $clubB = $tenant->runFor(new TenantKey('school', $schoolB->id), fn (): Club => Club::factory()->create(['school_id' => $schoolB->id]));

    $visibleIds = $tenant->runFor(new TenantKey('school', $schoolA->id), fn (): array => Club::query()->pluck('id')->all());

    expect($visibleIds)->toContain($platformClub->id, $clubA->id)->not->toContain($clubB->id);
});

it('marks all six club roots for the explicit platform visibility exception', function (): void {
    foreach ([Club::class, ClubStaff::class, ClubMember::class, ClubSchedule::class, ClubSession::class, ClubAttendance::class] as $model) {
        expect((new $model)->allowsPlatformSchoolRows())->toBeTrue();
    }
});

it('persists club requests through the single service path and keeps later transitions closed', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create());
    $student = User::factory()->create();
    $creator = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $creator->id, 'student_id' => $student->id]);

    $membership = $tenant->runFor(TenantKey::platform(), function () use ($club, $student, $creator): ClubMember {
        $service = app(ClubMembershipService::class);
        $id = $service->request(clubId: $club->id, studentId: $student->id, createdBy: $creator->id);
        expect(ClubMember::query()->whereKey($id)->exists())->toBeTrue();

        expect(fn () => $service->activate(membershipId: $id, actorId: $creator->id))->toThrow(LogicException::class);
        expect(fn () => $service->request(clubId: $club->id, studentId: $student->id, createdBy: $creator->id))->toThrow(LogicException::class);

        return ClubMember::query()->findOrFail($id);
    });

    $tenant->runFor(TenantKey::platform(), function () use ($membership): void {
        $membership->status = 'left';
        expect(fn () => $membership->save())->toThrow(LogicException::class);
        expect(fn () => ClubMember::query()->whereKey($membership->id)->update(['status' => 'left']))->toThrow(LogicException::class);
    });
});
