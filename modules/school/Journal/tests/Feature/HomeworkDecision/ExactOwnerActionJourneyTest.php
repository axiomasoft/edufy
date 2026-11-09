<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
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

it('wires exact confirmed Action -> Journal homework artifact effect with status, reconcile, replay, revoke, and lost-commit recovery on guarded PG16', function (): void {
    $f = JournalFixture::make();
    $witness = new SyntheticP10JournalHomeworkWitnesses;
    app()->instance(HomeworkTeacherDecisionPort::class, $witness);

    $submissionId = JournalFixture::run(fixture: $f, operation: function () use ($f): string {
        $assignment = app(AssignmentWriter::class)->issue(
            input: new AssignmentInput(
                classSubjectId: $f['subject']->id,
                source: 'teacher',
                description: 'Докажите теорему Пифагора.',
                classId: $f['class']->id,
            ),
            actorId: $f['teacher']->id,
        );
        $sub = Submission::query()->where('assignment_id', $assignment->id)->firstOrFail();
        app(SubmissionWriter::class)->submit(
            submissionId: $sub->id,
            studentId: $f['student']->id,
            contentText: 'Сумма квадратов катетов равна квадрату гипотенузы.',
        );

        return (string) $sub->id;
    });

    $aiTaskId = (string) Str::uuid7();
    $aiFacts = new HomeworkOwnerFacts($aiTaskId, ['feedback' => 'Решение полное']);
    $aiFacts->state = 'completed';
    $aiFacts->bind();

    JournalFixture::run(fixture: $f, operation: function () use ($f, $submissionId, $aiTaskId, $witness): void {
        $service = app(HomeworkTeacherDecisionService::class);
        $submission = Submission::query()->findOrFail($submissionId);
        $schoolId = (string) $f['school']->id;

        // Inside-transaction call must fail closed before external IO
        DB::transaction(function () use ($service, $schoolId, $submission, $f, $aiTaskId): void {
            expect(fn () => $service->applyConfirmedActionArtifact(
                schoolId: $schoolId,
                submissionId: (string) $submission->id,
                assignmentId: (string) $submission->assignment_id,
                studentId: (string) $f['student']->id,
                actorId: (string) $f['teacher']->id,
                aiTaskId: $aiTaskId,
                actionId: 'act-tx',
                operationId: 'op-tx',
                proposalDigest: 'sha256:tx',
                aiArtifactPayload: ['suggested_value' => '5'],
            ))->toThrow(DomainException::class, 'HOMEWORK_DECISION_REQUIRES_NO_ENCLOSING_TRANSACTION');
        });

        $opConfirm = (string) Str::uuid7();
        $applied = $service->applyConfirmedActionArtifact(
            schoolId: $schoolId,
            submissionId: (string) $submission->id,
            assignmentId: (string) $submission->assignment_id,
            studentId: (string) $f['student']->id,
            actorId: (string) $f['teacher']->id,
            aiTaskId: $aiTaskId,
            actionId: 'act-hw-1',
            operationId: $opConfirm,
            proposalDigest: 'sha256:hw-1',
            aiArtifactPayload: ['suggested_value' => '5', 'summary' => 'Доказательство верное'],
            persistToSubmission: true,
        );

        // H07: Confirming the AI action transitions submission to ai_checked and stores artifact, but writes ZERO official marks!
        expect($applied->stage)->toBe('artifact_confirmed_awaiting_h07_decision')
            ->and($applied->officialMarkRecorded)->toBeFalse()
            ->and(Mark::query()->where('submission_id', $submission->id)->count())->toBe(0)
            ->and($submission->fresh()?->status->value)->toBe('ai_checked')
            ->and($submission->fresh()?->ai_suggested_value)->toBe('5');

        // Idempotent replay
        $replayed = $service->applyConfirmedActionArtifact(
            schoolId: $schoolId,
            submissionId: (string) $submission->id,
            assignmentId: (string) $submission->assignment_id,
            studentId: (string) $f['student']->id,
            actorId: (string) $f['teacher']->id,
            aiTaskId: $aiTaskId,
            actionId: 'act-hw-1',
            operationId: $opConfirm,
            proposalDigest: 'sha256:hw-1',
            aiArtifactPayload: ['suggested_value' => '5', 'summary' => 'Доказательство верное'],
            persistToSubmission: true,
        );
        expect($replayed->replayed)->toBeTrue();

        // Lost-commit reconciliation
        $lostOp = (string) Str::uuid7();
        $witness->seedLostCommitDecision(
            schoolId: $schoolId,
            submissionId: (string) $submission->id,
            assignmentId: (string) $submission->assignment_id,
            studentId: (string) $f['student']->id,
            actorId: (string) $f['teacher']->id,
            aiTaskId: $aiTaskId,
            actionId: 'act-hw-lost',
            operationId: $lostOp,
            decisionDigest: 'sha256:lost-hw',
            decisionKind: 'feedback_only',
            teacherFeedback: 'Восстановлено после разрыва соединения',
        );
        $reconciled = $service->reconcile(
            schoolId: $schoolId,
            submissionId: (string) $submission->id,
            actionId: 'act-hw-lost',
            operationId: $lostOp,
        );
        expect($reconciled->recoveredFromLostCommit)->toBeTrue();

        // Revoke before official mark is recorded
        $revoked = $service->revokeActionArtifact(
            schoolId: $schoolId,
            submissionId: (string) $submission->id,
            actionId: 'act-hw-1',
            operationId: (string) Str::uuid7(),
            actorId: (string) $f['teacher']->id,
            reason: 'Пересчёт артефакта по новой версии ответа',
            persistToSubmission: true,
        );
        expect($revoked->stage)->toBe('artifact_revoked')
            ->and($submission->fresh()?->ai_feedback['artifact_revoked'] ?? false)->toBeTrue();
    });
});
