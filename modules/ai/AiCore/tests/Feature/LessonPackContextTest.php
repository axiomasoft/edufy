<?php

declare(strict_types=1);

use AiCore\Application\Lessons\BindLessonPackContext;
use AiCore\Contracts\Lessons\CompleteSolutionPolicyPort;
use AiCore\Contracts\Lessons\LessonAssignmentSourcePort;
use AiCore\Contracts\Lessons\LessonPackProducerPort;
use AiCore\Contracts\Lessons\LessonProcessingAdmissionPort;
use AiCore\Contracts\Lessons\LessonSubjectAudiencePort;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed Unavailable lesson pack adapters by default in AiCoreServiceProvider', function (): void {
    $learnerId = (string) Str::uuid7();

    expect(fn () => app(BindLessonPackContext::class)->prepare([
        'branch' => 'independent',
        'actor_id' => $learnerId,
        'learner_id' => $learnerId,
        'school_id' => (string) Str::uuid7(),
        'class_id' => (string) Str::uuid7(),
        'topic_id' => 'topic-1',
        'entry_id' => 'entry-1',
        'goal' => 'Изучить тему',
        'mode' => 'explain',
    ]))->toThrow(CapabilityUnavailable::class);
});

it('persists idempotent assignment and independent lesson pack bindings onto AiSession on PG16 and detects idempotency conflict', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(LessonProcessingAdmissionPort::class, $witness);
    app()->instance(CompleteSolutionPolicyPort::class, $witness);
    app()->instance(LessonPackProducerPort::class, $witness);
    app()->instance(LessonSubjectAudiencePort::class, $witness);
    app()->instance(LessonAssignmentSourcePort::class, $witness);

    $schoolId = (string) Str::uuid7();
    $learnerId = (string) Str::uuid7();
    $classId = (string) Str::uuid7();
    $classSubjectId = (string) Str::uuid7();
    $disciplineId = (string) Str::uuid7();
    $assignmentId = (string) Str::uuid7();
    $topicId = (string) Str::uuid7();
    $entryId = (string) Str::uuid7();

    $witness->assignments["{$schoolId}|{$assignmentId}"] = [
        'status' => 'available',
        'reason' => null,
        'school_id' => $schoolId,
        'assignment_id' => $assignmentId,
        'class_subject_id' => $classSubjectId,
        'class_id' => $classId,
        'group_id' => null,
        'topic_id' => $topicId,
        'entry_id' => $entryId,
        'assignment_revision' => 'asg-rev-10',
        'observed_at' => '2026-10-15T08:00:00.000000Z',
    ];
    $witness->subjectAudiences["{$schoolId}|{$classSubjectId}"] = [
        'status' => 'available',
        'reason' => null,
        'school_id' => $schoolId,
        'learner_id' => $learnerId,
        'class_subject_id' => $classSubjectId,
        'discipline_id' => $disciplineId,
        'class_id' => $classId,
        'group_id' => null,
        'teacher_id' => (string) Str::uuid7(),
        'ai_enabled' => true,
        'teaching_revision' => 'teach-rev-10',
        'observed_at' => '2026-10-15T08:00:00.000000Z',
    ];

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $learnerId, $assignmentId, $topicId, $entryId, $disciplineId, $classId): void {
        $session = AiSession::query()->create([
            'student_id' => $learnerId,
            'school_id' => $schoolId,
            'initiated_by' => $learnerId,
            'status' => AiSessionStatus::Active,
            'learning_context_revision' => 0,
            'tasks_total' => 0,
            'tasks_completed' => 0,
            'hint_requests' => 0,
            'self_corrections' => 0,
            'closure_attempts' => 0,
        ]);

        $opId = (string) Str::uuid7();
        $request = [
            'branch' => 'assignment',
            'actor_id' => $learnerId,
            'learner_id' => $learnerId,
            'school_id' => $schoolId,
            'assignment_id' => $assignmentId,
            'lesson_date' => '2026-10-15',
            'section_index' => 0,
            'requested_material_revision' => 1,
            'goal' => 'Разобрать домашнее задание по дробям',
            'mode' => 'practice',
            'checkpoint' => 'Шаг 1',
        ];

        $first = app(BindLessonPackContext::class)->bindToSession($session->id, $opId, 0, $request);
        $replay = app(BindLessonPackContext::class)->bindToSession($session->id, $opId, 0, $request);

        expect($first['replayed'])->toBeFalse()
            ->and($replay['replayed'])->toBeTrue()
            ->and($replay['learning_context_revision'])->toBe(1)
            ->and($replay['binding']['assignment_revision'])->toBe('asg-rev-10');

        $session->refresh();
        expect($session->learning_context_revision)->toBe(1)
            ->and($session->class_id)->toBe($classId)
            ->and($session->discipline_id)->toBe($disciplineId)
            ->and($session->kb_topic_id)->toBe($topicId)
            ->and($session->cnt_module_id)->toBe($entryId);

        // Same operationId with different payload fails with IDEMPOTENCY_CONFLICT.
        $changed = $request;
        $changed['goal'] = 'Другая цель под тем же operation_id';
        expect(fn () => app(BindLessonPackContext::class)->bindToSession($session->id, $opId, 0, $changed))
            ->toThrow(LogicException::class, 'IDEMPOTENCY_CONFLICT');
    });
});
