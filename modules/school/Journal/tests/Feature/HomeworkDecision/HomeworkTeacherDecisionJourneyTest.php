<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Journal\Application\HomeworkDecision\HomeworkTeacherDecisionService;
use Journal\Contracts\AssignmentInput;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\HomeworkDecision\HomeworkTeacherDecisionPort;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Tests\Feature\Marks\JournalFixture;
use Journal\Tests\Support\HomeworkOwnerFacts;
use Journal\Tests\Support\SyntheticP10JournalHomeworkWitnesses;
use SchoolOrg\Tests\Support\SchoolPolicy;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    SchoolPolicy::forEverySchool();
});

it('qualifies the distinct Journal homework teacher decision predicate (H07) on guarded PG16 without inferring official grades from single action approvals', function (): void {
    $f = JournalFixture::make();
    $witness = new SyntheticP10JournalHomeworkWitnesses;
    app()->instance(HomeworkTeacherDecisionPort::class, $witness);

    $submissionId = JournalFixture::run(fixture: $f, operation: function () use ($f): string {
        $assignment = app(AssignmentWriter::class)->issue(
            input: new AssignmentInput(
                classSubjectId: $f['subject']->id,
                source: 'teacher',
                description: 'Решите систему линейных уравнений.',
                classId: $f['class']->id,
            ),
            actorId: $f['teacher']->id,
        );
        $sub = Submission::query()->where('assignment_id', $assignment->id)->firstOrFail();
        app(SubmissionWriter::class)->submit(
            submissionId: $sub->id,
            studentId: $f['student']->id,
            contentText: 'x = 3, y = 4',
        );

        return (string) $sub->id;
    });

    $aiTaskId = (string) Str::uuid7();
    $aiFacts = new HomeworkOwnerFacts($aiTaskId, ['feedback' => 'Предложена оценка 5']);
    $aiFacts->state = 'completed';
    $aiFacts->bind();

    JournalFixture::run(fixture: $f, operation: function () use ($f, $submissionId, $aiTaskId): void {
        $service = app(HomeworkTeacherDecisionService::class);
        $submission = Submission::query()->findOrFail($submissionId);
        $schoolId = (string) $f['school']->id;

        $actionOpId = (string) Str::uuid7();
        $artifact = $service->applyConfirmedActionArtifact(
            schoolId: $schoolId,
            submissionId: (string) $submission->id,
            assignmentId: (string) $submission->assignment_id,
            studentId: (string) $f['student']->id,
            actorId: (string) $f['teacher']->id,
            aiTaskId: $aiTaskId,
            actionId: 'act-h07-pg16',
            operationId: $actionOpId,
            proposalDigest: 'sha256:h07-prop',
            aiArtifactPayload: ['suggested_value' => '5', 'summary' => 'AI предлагает 5'],
            persistToSubmission: true,
        );

        // Step 1 never writes an official Mark
        expect($artifact->officialMarkRecorded)->toBeFalse()
            ->and(Mark::query()->where('submission_id', $submission->id)->count())->toBe(0);

        // Single-operation grade inference attempt is rejected
        expect(fn () => $service->decideHomeworkOutcome(
            schoolId: $schoolId,
            submissionId: (string) $submission->id,
            assignmentId: (string) $submission->assignment_id,
            studentId: (string) $f['student']->id,
            actorId: (string) $f['teacher']->id,
            aiTaskId: $aiTaskId,
            actionId: 'act-h07-pg16',
            actionConfirmationOperationId: $actionOpId,
            decisionOperationId: $actionOpId,
            decisionDigest: 'sha256:h07-same-op',
            decisionKind: 'record_official_mark',
            markValue: '5',
            persistToJournal: true,
        ))->toThrow(DomainException::class, 'H07_DISTINCT_TEACHER_DECISION_OPERATION_REQUIRED');

        // Step 2: Distinct teacher decision with teacher-chosen mark '4' (overriding AI's suggested '5') records official Mark and returns submission
        $decisionOpId = (string) Str::uuid7();
        $decision = $service->decideHomeworkOutcome(
            schoolId: $schoolId,
            submissionId: (string) $submission->id,
            assignmentId: (string) $submission->assignment_id,
            studentId: (string) $f['student']->id,
            actorId: (string) $f['teacher']->id,
            aiTaskId: $aiTaskId,
            actionId: 'act-h07-pg16',
            actionConfirmationOperationId: $actionOpId,
            decisionOperationId: $decisionOpId,
            decisionDigest: 'sha256:h07-distinct-dec',
            decisionKind: 'record_official_mark',
            markValue: '4',
            teacherFeedback: 'Ответ верный, но не записана проверка подстановкой.',
            persistToJournal: true,
        );

        $mark = Mark::query()->where('submission_id', $submission->id)->firstOrFail();
        expect($decision->h07PredicateQualified)->toBeTrue()
            ->and($decision->officialMarkRecorded)->toBeTrue()
            ->and($decision->officialMarkId)->toBe((string) $mark->id)
            ->and($mark->value)->toBe('4')
            ->and($mark->source->value)->toBe('ai_confirmed')
            ->and($mark->ai_task_id)->toBe($aiTaskId)
            ->and($submission->fresh()?->status->value)->toBe('returned')
            ->and($submission->fresh()?->mark_id)->toBe((string) $mark->id);

        // Cannot revoke artifact after official mark is recorded and returned
        expect(fn () => $service->revokeActionArtifact(
            schoolId: $schoolId,
            submissionId: (string) $submission->id,
            actionId: 'act-h07-pg16',
            operationId: (string) Str::uuid7(),
            actorId: (string) $f['teacher']->id,
            reason: 'Поздняя отмена после выставления оценки',
            persistToSubmission: true,
        ))->toThrow(DomainException::class, 'HOMEWORK_ACTION_CANNOT_REVOKE_AFTER_OFFICIAL_RETURN');
    });
});
