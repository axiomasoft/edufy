<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Contingent\Contracts\TransferProcess;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Journal\Application\Ports\Notifications\NotificationChannel;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\AssignmentInput;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\AttendanceInput;
use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\ClassSessionWriter;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Notifications\Domain\Models\NotificationPreference;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use Tests\Support\EnrollmentOrderFixture;
use Tests\Support\Scenarios\TransferWorld;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->seed(DatabaseSeeder::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('SC-TRANSFER-013 preserves marks attendance and submissions in A without copying them to B or changing C', function (): void {
    $world = TransferWorld::withSchools('A', 'B', 'C');
    p52EnableTransferNotifications($world);

    $history = $world->school('A')->run(function () use ($world): array {
        $scale = GradeScale::factory()->create([
            'school_id' => $world->schoolIds['A'],
            'scale_type' => 'numeric_5',
            'config' => ['values' => ['1', '2', '3', '4', '5']],
        ]);
        $subject = ClassSubject::factory()->create([
            'school_id' => $world->schoolIds['A'],
            'class_id' => $world->school('A')->class->id,
            'group_id' => null,
            'teacher_id' => $world->actorIds['A'],
            'scale_id' => $scale->id,
            'discipline_id' => Discipline::factory(),
        ]);
        $term = AcademicTerm::factory()->create([
            'school_id' => $world->schoolIds['A'],
            'academic_year_id' => $world->school('A')->academicYear->id,
        ]);
        $session = ClassSession::factory()->create([
            'school_id' => $world->schoolIds['A'],
            'class_subject_id' => $subject->id,
            'planned_teacher_id' => $world->actorIds['A'],
            'date' => '2026-09-14',
        ]);
        app(ClassSessionWriter::class)->conduct(
            sessionId: $session->id,
            actorId: $world->actorIds['A'],
            topic: 'Исторический урок до перевода',
        );

        $marks = app(MarkWriter::class);
        $root = $marks->record(
            input: new MarkInput(
                studentId: $world->student->id,
                classSubjectId: $subject->id,
                kind: 'current',
                value: '3',
                scaleId: $scale->id,
                classSessionId: $session->id,
                termId: $term->id,
            ),
            actorId: $world->actorIds['A'],
        );
        $correction = $marks->correct(
            markId: $root->id,
            value: '4',
            actorId: $world->actorIds['A'],
            comment: 'Исправлено учителем',
        );
        app(AttendanceWriter::class)->mark(
            sessionId: $session->id,
            marks: [new AttendanceInput(studentId: $world->student->id, status: 'present')],
            actorId: $world->actorIds['A'],
        );
        $assignment = app(AssignmentWriter::class)->issue(
            input: new AssignmentInput(
                classSubjectId: $subject->id,
                source: 'teacher',
                description: 'Задание до перевода',
                studentId: $world->student->id,
            ),
            actorId: $world->actorIds['A'],
        );
        $submission = Submission::query()->where('assignment_id', $assignment->id)->sole();
        app(SettingsPort::class)->put(
            key: 'ai.homework_check_mode',
            level: 'class_subject',
            scopeId: $subject->id,
            value: 'off',
        );
        app(SubmissionWriter::class)->submit(
            submissionId: $submission->id,
            studentId: $world->student->id,
            contentText: 'Ответ до перевода',
        );

        $models = [
            'session' => ClassSession::query()->findOrFail($session->id),
            'root_mark' => Mark::query()->findOrFail($root->id),
            'correction' => Mark::query()->findOrFail($correction->id),
            'attendance' => Attendance::query()->where('class_session_id', $session->id)->sole(),
            'assignment' => Assignment::query()->findOrFail($assignment->id),
            'submission' => Submission::query()->findOrFail($submission->id),
        ];

        return [
            'ids' => array_map(function (Model $model): string {
                $key = $model->getKey();
                assert(is_string($key));

                return $key;
            }, $models),
            'rows' => array_map(fn (Model $model): array => $model->getRawOriginal(), $models),
            'root_id' => $root->rootId,
            'correction_id' => $correction->id,
        ];
    });

    $schoolC = $world->school('C')->run(function () use ($world): array {
        $scale = GradeScale::factory()->create(['school_id' => $world->schoolIds['C']]);
        $subject = ClassSubject::factory()->create([
            'school_id' => $world->schoolIds['C'],
            'class_id' => $world->school('C')->class->id,
            'group_id' => null,
            'teacher_id' => $world->actorIds['C'],
            'scale_id' => $scale->id,
            'discipline_id' => Discipline::factory(),
        ]);
        $mark = Mark::factory()->create([
            'school_id' => $world->schoolIds['C'],
            'student_id' => $world->student->id,
            'class_subject_id' => $subject->id,
            'scale_id' => $scale->id,
            'graded_by' => $world->actorIds['C'],
        ]);

        return ['id' => $mark->id, 'row' => Mark::query()->findOrFail($mark->id)->getRawOriginal()];
    });

    p52CompleteLearningTransfer($world);

    $world->school('A')->run(function () use ($history): void {
        $classes = [
            'session' => ClassSession::class,
            'root_mark' => Mark::class,
            'correction' => Mark::class,
            'attendance' => Attendance::class,
            'assignment' => Assignment::class,
            'submission' => Submission::class,
        ];
        foreach ($classes as $key => $class) {
            expect($class::query()->findOrFail($history['ids'][$key])->getRawOriginal())->toBe($history['rows'][$key]);
        }
        expect(app(MarkWriter::class)->effective([$history['root_id']])[$history['root_id']]->id)
            ->toBe($history['correction_id']);
    });

    $world->school('B')->run(function () use ($history, $world): void {
        expect(Mark::query()->where('student_id', $world->student->id)->count())->toBe(0)
            ->and(Attendance::query()->where('student_id', $world->student->id)->count())->toBe(0)
            ->and(Assignment::query()->where('student_id', $world->student->id)->count())->toBe(0)
            ->and(Submission::query()->where('student_id', $world->student->id)->count())->toBe(0)
            ->and(app(MarkWriter::class)->effective([$history['root_id']]))->toBe([]);
    });

    $world->school('C')->run(function () use ($schoolC): void {
        expect(Mark::query()->findOrFail($schoolC['id'])->getRawOriginal())->toBe($schoolC['row']);
    });
});

function p52EnableTransferNotifications(TransferWorld $world): void
{
    foreach ([$world->student, $world->school('A')->actor, $world->school('B')->actor, $world->school('C')->actor] as $user) {
        foreach (NotificationChannel::cases() as $channel) {
            NotificationPreference::factory()->create([
                'user_id' => $user->id,
                'category' => 'enrollment',
                'channel' => $channel,
                'is_enabled' => $channel === NotificationChannel::InApp,
            ]);
        }
    }
}

function p52CompleteLearningTransfer(TransferWorld $world): void
{
    $transferId = $world->school('A')->run(function () use ($world): string {
        $process = app(TransferProcess::class);
        $id = $process->initiate(
            payload: [
                'student_id' => $world->student->id,
                'from_school_id' => $world->schoolIds['A'],
                'to_school_id' => $world->schoolIds['B'],
            ],
            actorId: $world->actorIds['A'],
        );
        $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $world->actorIds['A']);
        $process->fire(edge: 'transfer.donor_release', transferId: $id, payload: EnrollmentOrderFixture::payload(['agreed_exit_date' => '2026-09-15'], edge: 'transfer.donor_release', subjectId: $id), actorId: $world->actorIds['A']);

        return $id;
    });

    $world->school('B')->run(function () use ($transferId, $world): void {
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.accept', transferId: $transferId, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $transferId), actorId: $world->actorIds['B']);
        $process->fire(edge: 'transfer.complete', transferId: $transferId, payload: [], actorId: $world->actorIds['B']);
    });
}
