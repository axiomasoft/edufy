<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Application\Homework\ConfirmAiCheck;
use Journal\Application\Homework\RejectAiCheck;
use Journal\Application\Homework\ReviewAndReturn;
use Journal\Application\HomeworkDecision\ApplyHomeworkArchiveIntent;
use Journal\Application\HomeworkDecision\HomeworkTeacherDecisionService;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Contracts\HomeworkDecision\HomeworkTeacherDecisionPort;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Tests\Feature\Marks\JournalFixture;
use Journal\Tests\Support\ScriptedFiles;
use Journal\Tests\Support\SyntheticP10JournalHomeworkWitnesses;

uses(ServiceTestCase::class, CommittedDatabase::class);

final class RecoveryTestEffect extends Model
{
    use BelongsToTenant;

    protected $table = 'jrn_homework_effects';

    protected $keyType = 'string';

    public $incrementing = false;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00 UTC'));
});

function withHomeworkEffectSubmission(string $status, Closure $test): void
{
    $f = JournalFixture::make();
    JournalFixture::run($f, function () use ($f, $status, $test): void {
        $assignment = Assignment::factory()->create([
            'school_id' => $f['school']->id, 'class_subject_id' => $f['subject']->id,
            'student_id' => $f['student']->id, 'created_by' => $f['teacher']->id,
            'class_session_id' => $f['session']->id, 'term_id' => $f['term']->id,
        ]);
        $submission = Submission::factory()->create([
            'school_id' => $assignment->school_id, 'assignment_id' => $assignment->id,
            'student_id' => $f['student']->id, 'status' => $status, 'submitted_at' => now(),
            'ai_task_id' => $status === 'ai_checked' ? (string) Str::uuid7() : null,
            'term_id' => $f['term']->id,
        ]);
        $test($submission, $f['teacher']->id);
    });
}

it('calls each AI and Files operation outside SQL during homework review', function (string $action): void {
    withHomeworkEffectSubmission($action === 'manual' ? 'submitted' : 'ai_checked', function ($submission, $actor) use ($action): void {
        $levels = [];
        $observe = function ($result = null) use (&$levels) {
            return function () use (&$levels, $result) {
                $levels[] = DB::transactionLevel();

                return $result;
            };
        };
        $files = Mockery::mock(ArchiveAttachments::class);
        $tasks = Mockery::mock(AgentTaskReader::class);
        $confirmation = Mockery::mock(TaskConfirmation::class);
        app()->instance(ArchiveAttachments::class, $files);
        app()->instance(AgentTaskReader::class, $tasks);
        app()->instance(TaskConfirmation::class, $confirmation);
        if ($action !== 'reject') {
            $files->shouldReceive('archive')->once()->andReturnUsing($observe());
        }
        if ($action === 'confirm') {
            $tasks->shouldReceive('isAwaitingConfirmation')->once()->andReturnUsing($observe(true));
            $tasks->shouldReceive('output')->twice()->andReturnUsing($observe(['value' => '4']));
            $tasks->shouldReceive('isAttested')->once()->andReturnUsing($observe(true));
            $confirmation->shouldReceive('confirm')->once()->andReturnUsing($observe());
            app(ConfirmAiCheck::class)->confirm($submission->id, $actor, '4');
        } elseif ($action === 'reject') {
            $tasks->shouldReceive('status')->once()->andReturnUsing($observe('awaiting_confirmation'));
            $confirmation->shouldReceive('reject')->once()->andReturnUsing($observe());
            app(RejectAiCheck::class)->reject($submission->id, $actor, 'Исправить');
        } else {
            app(ReviewAndReturn::class)->return($submission->id, $actor, '4');
        }

        expect(array_unique($levels))->toBe([0])
            ->and($submission->fresh()->status->value)->toBe($action === 'reject' ? 'teacher_reviewed' : 'returned');
        if ($action !== 'reject') {
            expect(RecoveryTestEffect::query()->sole()->state)->toBe('archive_completed');
        }
    });
})->with(['confirm', 'reject', 'manual']);

it('recovers lost local commits for an artifact and a decision and returns the same mark on replay', function (): void {
    withHomeworkEffectSubmission('submitted', function ($submission, $actor): void {
        $remote = new SyntheticP10JournalHomeworkWitnesses;
        $levels = [];
        $port = Mockery::mock(HomeworkTeacherDecisionPort::class);
        foreach (['applyConfirmedHomeworkActionArtifact' => 2, 'recordDistinctTeacherHomeworkDecision' => 3] as $method => $count) {
            $port->shouldReceive($method)->times($count)->andReturnUsing(function (...$args) use ($remote, $method, &$levels) {
                $levels[] = DB::transactionLevel();

                return $remote->$method(...$args);
            });
        }
        app()->instance(HomeworkTeacherDecisionPort::class, $port);
        $tasks = Mockery::mock(AgentTaskReader::class);
        $tasks->shouldReceive('isAttested')->once()->andReturnUsing(function () use (&$levels): bool {
            $levels[] = DB::transactionLevel();

            return true;
        });
        app()->instance(AgentTaskReader::class, $tasks);
        $files = Mockery::mock(ArchiveAttachments::class);
        $files->shouldReceive('archive')->once()->andReturnUsing(function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });
        app()->instance(ArchiveAttachments::class, $files);
        $service = app(HomeworkTeacherDecisionService::class);
        $common = [
            'schoolId' => $submission->school_id, 'submissionId' => $submission->id,
            'assignmentId' => $submission->assignment_id, 'studentId' => $submission->student_id,
            'actorId' => $actor, 'aiTaskId' => (string) Str::uuid7(), 'actionId' => 'check',
        ];
        $artifact = [...$common, 'operationId' => (string) Str::uuid7(), 'proposalDigest' => 'proposal',
            'aiArtifactPayload' => ['summary' => 'Checked']];
        $service->applyConfirmedActionArtifact(...$artifact);
        $receipt = $service->applyConfirmedActionArtifact(...[...$artifact, 'persistToSubmission' => true]);
        expect($receipt->replayed)->toBeTrue()->and($submission->fresh()->status->value)->toBe('ai_checked');

        $decision = [...$common, 'actionConfirmationOperationId' => $artifact['operationId'],
            'decisionOperationId' => (string) Str::uuid7(), 'decisionDigest' => 'decision',
            'decisionKind' => 'record_official_mark', 'markValue' => '4'];
        $service->decideHomeworkOutcome(...$decision);
        expect(Mark::query()->count())->toBe(0)->and(RecoveryTestEffect::query()->count())->toBe(0);
        $decision['persistToJournal'] = true;
        $recovered = $service->decideHomeworkOutcome(...$decision);
        $repeat = $service->decideHomeworkOutcome(...$decision);
        expect($recovered->replayed)->toBeTrue()->and($recovered->recoveredFromLostCommit)->toBeTrue()
            ->and($repeat->replayed)->toBeTrue()->and($repeat->recoveredFromLostCommit)->toBeFalse()
            ->and($recovered->officialMarkRecorded)->toBeTrue()->and($repeat->officialMarkId)->toBe($recovered->officialMarkId)
            ->and(Mark::query()->sole()->id)->toBe($repeat->officialMarkId)
            ->and(RecoveryTestEffect::query()->sole()->mark_id)->toBe($repeat->officialMarkId)
            ->and($submission->fresh()->status->value)->toBe('returned')->and($levels)->toBe(array_fill(0, 7, 0));
    });
});

it('preserves the returned mark across archive failures and reuses the intent key', function (bool $exhaust): void {
    withHomeworkEffectSubmission('submitted', function ($submission, $actor) use ($exhaust): void {
        $files = ScriptedFiles::current();
        $files->archiveKeys = [];
        $files->unavailable = true;
        app(ReviewAndReturn::class)->return($submission->id, $actor, '4');
        $effect = RecoveryTestEffect::query()->sole();
        $key = "jrn:archive:{$submission->school_id}:{$submission->id}:{$effect->decision_operation_id}";
        expect($effect->state)->toBe('archive_pending')->and((int) $effect->attempt_count)->toBe(1)
            ->and(CarbonImmutable::parse($effect->next_retry_at)->isFuture())->toBeTrue()
            ->and($effect->last_error)->toContain('wire:unavailable:not_applied')
            ->and($submission->fresh()->status->value)->toBe('returned')
            ->and($effect->mark_id)->toBe(Mark::query()->sole()->id);

        $sweep = fn () => app(ApplyHomeworkArchiveIntent::class)->sweepSchool($submission->school_id);
        expect($sweep())->toBe(0);
        $files->unavailable = $exhaust;
        $attempts = $exhaust ? 12 : 2;
        for ($i = 2; $i <= $attempts; $i++) {
            $this->travelTo(CarbonImmutable::parse($effect->next_retry_at)->addSecond());
            expect($sweep())->toBe($exhaust ? 0 : 1);
            $effect->refresh();
        }
        expect($effect->state)->toBe($exhaust ? 'archive_failed' : 'archive_completed')
            ->and((int) $effect->attempt_count)->toBe($attempts)->and($effect->next_retry_at)->toBeNull()
            ->and($effect->completed_at === null)->toBe($exhaust)->and($sweep())->toBe(0)
            ->and($files->archiveKeys)->toBe(array_fill(0, $attempts, $key))
            ->and(Mark::query()->sole()->id)->toBe($effect->mark_id);
    });
})->with(['retry succeeds' => false, 'twelfth failure' => true]);

it('fences a late archive result after another worker claims the expired lease', function (bool $lateFailure): void {
    withHomeworkEffectSubmission('submitted', function ($submission, $actor) use ($lateFailure): void {
        $files = Mockery::mock(ArchiveAttachments::class);
        $calls = 0;
        $files->shouldReceive('archive')->twice()->andReturnUsing(function () use (&$calls, $lateFailure): void {
            if (++$calls === 2) {
                throw new RuntimeException('second claimant failed');
            }
            $effect = RecoveryTestEffect::query()->sole();
            $this->travel(31)->seconds();
            app(ApplyHomeworkArchiveIntent::class)->processOne($effect->id);
            if ($lateFailure) {
                throw new RuntimeException('stale first failure');
            }
        });
        app()->instance(ArchiveAttachments::class, $files);
        app(ReviewAndReturn::class)->return($submission->id, $actor, '4');
        $effect = RecoveryTestEffect::query()->sole();
        expect($effect->state)->toBe('archive_pending')->and((int) $effect->attempt_count)->toBe(2)
            ->and($effect->completed_at)->toBeNull()->and($effect->last_error)->toContain('second claimant failed');
    });
})->with(['late success' => false, 'late failure' => true]);
