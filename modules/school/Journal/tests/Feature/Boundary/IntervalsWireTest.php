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

/** C3.1 producer boundary: school.intervals.check — overlap per interval; an unanswerable student is never "no overlap". */
const INTERVALS_BEARER = 'school-intervals-check-bearer-00001';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'academy', 'sha256' => hash('sha256', INTERVALS_BEARER), 'testing' => true,
        'operations' => ['school.intervals.check']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    $this->states = [];
    $test = $this;
    app()->instance(StudentLessonReader::class, new class($test) implements StudentLessonReader
    {
        public function __construct(private object $test) {}

        public function forInterval(string $schoolId, array $studentIds, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): array
        {
            $id = $studentIds[0];
            $state = $this->test->states[$id] ?? 'lesson';
            $lesson = new StudentLessonData($schoolId, null, new DateTimeImmutable('2026-10-12T12:30:00+00:00'), new DateTimeImmutable('2026-10-12T13:15:00+00:00'));

            return [$id => match ($state) {
                'unavailable' => new StudentLessonReadResult($id, $schoolId, $startsAt, $endsAt, StudentLessonReadState::Unavailable, [], 'unknown_period_time'),
                'outside' => new StudentLessonReadResult($id, $schoolId, $startsAt, $endsAt, StudentLessonReadState::NotApplicable, [], 'not_enrolled'),
                default => new StudentLessonReadResult($id, $schoolId, $startsAt, $endsAt, StudentLessonReadState::Complete, [$lesson], null),
            }];
        }
    });
});

/** @param list<array{student_id: string, starts_at: string, ends_at: string}> $intervals */
function intervalsWire(?string $scope, array $intervals): TestResponse
{
    return test()->withToken(INTERVALS_BEARER)->postJson('/internal/v1/intervals/check', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'school', 'owner' => 'school', 'id' => $scope, 'purpose' => 'intervals.check'],
        'reason' => null, 'payload' => ['intervals' => $intervals], 'expected_revision' => null,
    ]);
}

it('answers overlap per interval and false for a student outside the school', function (): void {
    $school = School::factory()->create()->id;
    [$a, $b] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $this->states[$b] = 'outside';
    $r = intervalsWire($school, [
        ['student_id' => $a, 'starts_at' => '2026-10-12T12:00:00+00:00', 'ends_at' => '2026-10-12T13:00:00+00:00'],
        ['student_id' => $a, 'starts_at' => '2026-10-12T14:00:00+00:00', 'ends_at' => '2026-10-12T15:00:00+00:00'],
        ['student_id' => $b, 'starts_at' => '2026-10-12T12:00:00+00:00', 'ends_at' => '2026-10-12T13:00:00+00:00'],
    ]);
    expect($r->status())->toBe(200, (string) $r->getContent())
        ->and($r->json('data.result.outcomes'))->toBe([['index' => 0, 'overlaps' => true], ['index' => 1, 'overlaps' => false], ['index' => 2, 'overlaps' => false]]);
});

it('is unavailable when the school cannot answer for a student and refuses a missing school scope (kernel: invalid)', function (): void {
    $school = School::factory()->create()->id;
    $a = (string) Str::uuid7();
    $this->states[$a] = 'unavailable';
    expect(intervalsWire($school, [['student_id' => $a, 'starts_at' => '2026-10-12T12:00:00+00:00', 'ends_at' => '2026-10-12T13:00:00+00:00']])->status())->toBe(503)
        ->and(intervalsWire(null, [['student_id' => $a, 'starts_at' => '2026-10-12T12:00:00+00:00', 'ends_at' => '2026-10-12T13:00:00+00:00']])->status())->toBe(422);
});
