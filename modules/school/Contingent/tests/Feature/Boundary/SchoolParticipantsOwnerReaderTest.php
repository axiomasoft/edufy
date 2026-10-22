<?php

declare(strict_types=1);

use Contingent\Contracts\SchoolParticipantsReader;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Infrastructure\SchoolParticipantsEloquentReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(RefreshDatabase::class);

/** @return list<string> sorted student ids; the first is academic_leave, the rest active; one left row and a legacy-only student are excluded */
function seedParticipants(string $school, int $count): array
{
    $ids = [];
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $count, &$ids): void {
        for ($i = 0; $i < $count; $i++) {
            $ids[] = $id = (string) Str::uuid7();
            SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => $id, 'status' => $i === 0 ? 'academic_leave' : 'active']);
        }
        SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => (string) Str::uuid7(), 'status' => 'left', 'left_at' => '2026-05-31']);
        $year = AcademicYear::factory()->create(['school_id' => $school]);
        $class = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id]);
        StudentEnrollment::factory()->create(['school_id' => $school, 'class_id' => $class->id, 'student_id' => (string) Str::uuid7()]);
    });
    sort($ids, SORT_STRING);

    return $ids;
}

it('binds the owner contract to the concrete Eloquent reader', function (): void {
    expect(app(SchoolParticipantsReader::class))->toBeInstanceOf(SchoolParticipantsEloquentReader::class);
});

it('pages active and academic-leave students only, distinct, sorted, 100 per page with a cursor boundary', function (): void {
    $school = School::factory()->create()->id;
    $ids = seedParticipants($school, 101);
    $reader = app(SchoolParticipantsReader::class);

    $first = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => $reader->page($school, null));
    expect($first['participant_ids'])->toBe(array_slice($ids, 0, 100))
        ->and(array_unique($first['participant_ids']))->toHaveCount(100)
        ->and($first['next_cursor'])->toBe($ids[99]);

    $last = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => $reader->page($school, $ids[99]));
    expect($last)->toBe(['participant_ids' => [$ids[100]], 'next_cursor' => null]);

    $empty = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => $reader->page($school, $ids[100]));
    expect($empty)->toBe(['participant_ids' => [], 'next_cursor' => null]);

    $emptyCursor = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => $reader->page($school, ''));
    expect($emptyCursor['participant_ids'])->toBe(array_slice($ids, 0, 100));
});

it('keeps the existing next_cursor-on-exactly-100 behaviour', function (): void {
    $school = School::factory()->create()->id;
    $ids = seedParticipants($school, 100);

    $page = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(SchoolParticipantsReader::class)->page($school, null));
    expect($page['participant_ids'])->toBe($ids)->and($page['next_cursor'])->toBe($ids[99]);
});

it('does not union legacy StudentEnrollment rows and isolates schools', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    $ids = seedParticipants($school, 3);
    $otherIds = seedParticipants($other, 2);

    $page = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(SchoolParticipantsReader::class)->page($school, null));
    expect($page['participant_ids'])->toBe($ids)->and($page['next_cursor'])->toBeNull();

    expect($otherIds)->toHaveCount(2)
        ->and(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(SchoolParticipantsReader::class)->page($other, null)))
        ->toThrow(LogicException::class);
    $ownPage = app(TenantContext::class)->runFor(new TenantKey('school', $other), fn () => app(SchoolParticipantsReader::class)->page($other, null));
    expect($ownPage['participant_ids'])->toBe($otherIds);
});

it('reads the public owner pages with unchanged shape, rejects foreign school context and denies platform access to school rows', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    $ids = seedParticipants($school, 101);
    $otherIds = seedParticipants($other, 2);
    $reader = app(SchoolParticipantsReader::class);
    $tenant = app(TenantContext::class);

    expect($tenant->runFor(new TenantKey('school', $school), fn () => $reader->page($school, null)))
        ->toBe(['participant_ids' => array_slice($ids, 0, 100), 'next_cursor' => $ids[99]]);
    expect($tenant->runFor(new TenantKey('school', $school), fn () => $reader->page($school, $ids[99])))
        ->toBe(['participant_ids' => [$ids[100]], 'next_cursor' => null]);
    expect(fn () => $tenant->runFor(new TenantKey('school', $other), fn () => $reader->page($school, null)))
        ->toThrow(LogicException::class);
    expect($tenant->runFor(TenantKey::platform(), fn () => $reader->page($school, null)))
        ->toBe(['participant_ids' => [], 'next_cursor' => null]);
    expect($tenant->runFor(TenantKey::platform(), fn () => $reader->page($school, $ids[99])))
        ->toBe(['participant_ids' => [], 'next_cursor' => null]);
    expect($tenant->runFor(TenantKey::platform(), fn () => $reader->page($other, null)))
        ->toBe(['participant_ids' => [], 'next_cursor' => null]);
});
