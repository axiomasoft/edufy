<?php

declare(strict_types=1);

use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

it('never exposes another school sessions or attendance through tenant scopes', function (): void {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $tenant = app(TenantContext::class);
    $student = User::factory()->create();
    $marker = User::factory()->create();

    $clubA = $tenant->runForSchool($schoolA->id, fn (): Club => Club::factory()->create(['school_id' => $schoolA->id]));
    $clubB = $tenant->runForSchool($schoolB->id, fn (): Club => Club::factory()->create(['school_id' => $schoolB->id]));
    $sessionA = $tenant->runForSchool($schoolA->id, fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $clubA->id,
        'school_id' => $schoolA->id,
        'date' => '2026-09-08',
    ]));
    $sessionB = $tenant->runForSchool($schoolB->id, fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $clubB->id,
        'school_id' => $schoolB->id,
        'date' => '2026-09-08',
    ]));
    $attendanceB = $tenant->runForSchool($schoolB->id, fn (): ClubAttendance => ClubAttendance::factory()->create([
        'session_id' => $sessionB->id,
        'school_id' => $schoolB->id,
        'student_id' => $student->id,
        'marked_by' => $marker->id,
    ]));

    $visibleSessionIds = $tenant->runForSchool($schoolA->id, fn (): array => ClubSession::query()->pluck('id')->all());
    $visibleAttendanceIds = $tenant->runForSchool($schoolA->id, fn (): array => ClubAttendance::query()->pluck('id')->all());

    expect($visibleSessionIds)->toContain($sessionA->id)->not->toContain($sessionB->id);
    expect($visibleAttendanceIds)->not->toContain($attendanceB->id);
});
