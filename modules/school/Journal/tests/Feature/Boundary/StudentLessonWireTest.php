<?php

declare(strict_types=1);

use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Journal\Contracts\StudentLessonData;
use Journal\Contracts\StudentLessonReader;
use Journal\Contracts\StudentLessonReadResult;
use Journal\Contracts\StudentLessonReadState;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

/** C1.2 producer boundary: school.student_lesson_reader.for_interval (reader logic: Journal StudentLessonReader tests). */
const LESSON_BEARER = 'school-student-lesson-bearer-000001';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'academy', 'sha256' => hash('sha256', LESSON_BEARER), 'testing' => true,
        'operations' => ['school.student_lesson_reader.for_interval']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    app()->instance(StudentLessonReader::class, new class implements StudentLessonReader
    {
        public function forInterval(string $schoolId, array $studentIds, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): array
        {
            return [
                $studentIds[0] => new StudentLessonReadResult($studentIds[0], $schoolId, $startsAt, $endsAt, StudentLessonReadState::Complete,
                    [new StudentLessonData($schoolId, null, $startsAt, $endsAt)], null),
                $studentIds[1] => new StudentLessonReadResult($studentIds[1], $schoolId, $startsAt, $endsAt, StudentLessonReadState::Unavailable, [], 'unknown_period_time'),
            ];
        }
    });
});

/** @param list<string> $ids */
function lessonWire(string $school, string $scope, array $ids): TestResponse
{
    return test()->withToken(LESSON_BEARER)->postJson('/internal/v1/student-lesson-reader/for-interval', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'school', 'owner' => 'school', 'id' => $scope, 'purpose' => 'student_lesson_reader.for_interval'],
        'reason' => null, 'payload' => ['school_id' => $school, 'student_ids' => $ids, 'starts_at' => '2026-10-12T12:00:00+00:00', 'ends_at' => '2026-10-12T13:00:00+00:00'],
        'expected_revision' => null,
    ]);
}

it('answers each student with state, reason and lessons', function (): void {
    $school = School::factory()->create()->id;
    [$a, $b] = [(string) Str::uuid7(), (string) Str::uuid7()];

    $r = lessonWire($school, $school, [$a, $b]);
    expect($r->status())->toBe(200, (string) $r->getContent())
        ->and($r->json('data.result.0'))->toBe(['student_id' => $a, 'state' => 'complete', 'reason' => null, 'lessons' => [
            ['class_subject_id' => $school, 'session_id' => null, 'starts_at' => '2026-10-12T12:00:00+00:00', 'ends_at' => '2026-10-12T13:00:00+00:00']]])
        ->and($r->json('data.result.1'))->toBe(['student_id' => $b, 'state' => 'unavailable', 'reason' => 'unknown_period_time', 'lessons' => []]);
});

it('answers only in the scope of the payload school', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;

    expect(lessonWire($school, $other, [(string) Str::uuid7(), (string) Str::uuid7()])->status())->toBe(403);
});
