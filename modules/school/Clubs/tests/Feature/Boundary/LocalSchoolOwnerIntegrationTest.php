<?php

declare(strict_types=1);

use Clubs\Application\Ports\School\ScheduleSource;
use Clubs\Application\Ports\School\SchoolParticipants;
use Clubs\Application\Ports\School\SchoolReader;
use Clubs\Infrastructure\School\LocalScheduleSource;
use Clubs\Infrastructure\School\LocalSchoolParticipants;
use Clubs\Infrastructure\School\LocalSchoolReader;
use Contingent\Domain\Models\SchoolEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\CalendarDay;

require_once dirname(__DIR__, 2).'/Support/functions.php';

/**
 * Real container bindings of three Clubs local ports against the actual SchoolOrg and Contingent owners, their
 * factories and the schema. No owner contract is replaced: only foreign Identity facts are canonical references.
 */
beforeEach(fn () => clubsOwnerWorld($this));

afterEach(function (): void {
    clubsOwnerRestore();
});

it('serves the school reader, active school walk, calendar and participants page from the actual owners', function (): void {
    $tenant = app(TenantContext::class);
    $school = clubsSchool(['timezone' => 'Asia/Yekaterinburg']);
    $inactive = clubsSchool(['is_active' => false]);
    $other = clubsSchool();
    [$active, $leave, $left, $foreign] = [clubsAccount()->id, clubsAccount()->id, clubsAccount()->id, clubsAccount()->id];
    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $active, $leave, $left): void {
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $active, 'status' => 'active']);
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $leave, 'status' => 'academic_leave']);
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $left, 'status' => 'left', 'left_at' => now()->toDateString(), 'exit_basis' => 'parent_decision']);
    });
    $tenant->runFor(new TenantKey('school', $other->id), fn () => SchoolEnrollment::factory()->create(['school_id' => $other->id, 'student_id' => $foreign, 'status' => 'active']));

    $tenant->runFor(new TenantKey('school', $school->id), fn () => CalendarDay::withoutEvents(fn () => CalendarDay::factory()->create(['school_id' => $school->id, 'academic_year_id' => AcademicYear::factory()->create(['school_id' => $school->id, 'starts_on' => '2026-09-01', 'ends_on' => '2027-05-31'])->id, 'date' => '2026-11-04', 'day_type' => 'holiday', 'grade' => 5])));
    $tenant->runFor(new TenantKey('school', $other->id), fn () => CalendarDay::withoutEvents(fn () => CalendarDay::factory()->create(['school_id' => $other->id, 'academic_year_id' => AcademicYear::factory()->create(['school_id' => $other->id, 'starts_on' => '2026-09-01', 'ends_on' => '2027-05-31'])->id, 'date' => '2026-11-04', 'day_type' => 'holiday', 'grade' => 9])));

    expect(app(SchoolReader::class))->toBeInstanceOf(LocalSchoolReader::class)
        ->and(app(ScheduleSource::class))->toBeInstanceOf(LocalScheduleSource::class)
        ->and(app(SchoolParticipants::class))->toBeInstanceOf(LocalSchoolParticipants::class);

    $data = $tenant->runFor(new TenantKey('school', $school->id), fn () => app(SchoolReader::class)->get($school->id));
    expect($data?->id)->toBe($school->id)->and($data?->timezone)->toBe('Asia/Yekaterinburg')->and($data?->isActive)->toBeTrue();

    $schools = $tenant->runFor(TenantKey::platform(), fn (): array => app(ScheduleSource::class)->activeSchoolIds());
    expect($schools)->toContain($school->id, $other->id)->not->toContain($inactive->id);

    $days = $tenant->runFor(new TenantKey('school', $school->id), fn (): array => app(ScheduleSource::class)->calendar('2026-11-04'));
    expect($days)->toHaveCount(1)->and($days[0]->type)->toBe('holiday')->and($days[0]->grade)->toBe(5)
        ->and($tenant->runFor(new TenantKey('school', $school->id), fn (): array => app(ScheduleSource::class)->calendar('2026-11-05')))->toBe([]);

    $page = $tenant->runFor(new TenantKey('school', $school->id), fn (): array => app(SchoolParticipants::class)->page($school->id, null));
    $expected = [$active, $leave];
    sort($expected);
    expect($page['ids'])->toBe($expected)->and($page['next'])->toBeNull();
});
