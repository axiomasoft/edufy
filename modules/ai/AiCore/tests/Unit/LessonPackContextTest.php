<?php

declare(strict_types=1);

use AiCore\Application\Lessons\BindLessonPackContext;
use AiCore\Domain\Sessions\Guards\SocraticPromptContract;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableCompleteSolutionPolicy;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLessonAssignmentSource;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLessonPackProducer;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLessonProcessingAdmission;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLessonSubjectAudience;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed on default Unavailable SB1, SB2, SB4, SB5, and SB6 adapters', function (): void {
    expect(fn () => (new UnavailableLessonPackProducer)->readLessonPack('u1', 'u1', 's1', 'c1', 't1', 'e1', 0, 1))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => (new UnavailableLessonSubjectAudience)->observeSubjectAudience('u1', 'u1', 's1', 'cs1', '2026-10-15'))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => (new UnavailableLessonAssignmentSource)->observeAssignmentSource('u1', 'u1', 's1', 'asg1'))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => (new UnavailableCompleteSolutionPolicy)->assertModePermitted('explain', 'independent', 's1'))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => (new UnavailableLessonProcessingAdmission)->assertLessonBindingAdmitted('u1', 'u1', 's1', 'independent'))
        ->toThrow(CapabilityUnavailable::class);
});

it('binds independent and assignment lesson packs without touching SB3 timetable and refuses fallback on assignment withdrawal', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    $service = new BindLessonPackContext($witness, $witness, $witness, $witness, $witness);

    $learnerId = '0195f000-0000-7000-8000-000000000001';
    $schoolId = '0195f000-0000-7000-8000-000000000010';
    $classId = '0195f000-0000-7000-8000-000000000020';
    $classSubjectId = '0195f000-0000-7000-8000-000000000030';
    $assignmentId = '0195f000-0000-7000-8000-000000000040';

    // Independent branch binds SB1 + SB5 + SB6 and never touches SB3 or SB4.
    $independent = $service->prepare([
        'branch' => 'independent',
        'actor_id' => $learnerId,
        'learner_id' => $learnerId,
        'school_id' => $schoolId,
        'class_id' => $classId,
        'topic_id' => 'topic-fractions',
        'entry_id' => 'entry-1',
        'section_index' => 0,
        'requested_material_revision' => 2,
        'goal' => 'Разобрать сложение дробей',
        'mode' => 'explain',
    ]);

    expect($independent->branch)->toBe('independent')
        ->and($independent->materialRevision)->toBe(2)
        ->and($independent->intent->instructions())->toContain(SocraticPromptContract::DIRECTIVE)
        ->and($witness->slotReads)->toBe(0)
        ->and($witness->assignmentReads)->toBe(0);

    // Changing only observed_at on SB1 does NOT alter bindingRevision!
    $witness->lessonPacks["{$classId}|topic-fractions|entry-1|0"] = [
        'status' => 'available',
        'reason' => null,
        'pack_id' => 'pack-entry-1',
        'topic_id' => 'topic-fractions',
        'entry_id' => 'entry-1',
        'section_index' => 0,
        'material_revision' => 2,
        'content_hash' => hash('sha256', 'pack:topic-fractions:entry-1:0:r2'),
        'text' => 'Учебный фрагмент',
        'observed_at' => '2026-10-15T12:59:59.000000Z',
    ];
    $independentLater = $service->prepare([
        'branch' => 'independent',
        'actor_id' => $learnerId,
        'learner_id' => $learnerId,
        'school_id' => $schoolId,
        'class_id' => $classId,
        'topic_id' => 'topic-fractions',
        'entry_id' => 'entry-1',
        'section_index' => 0,
        'requested_material_revision' => 2,
        'goal' => 'Другая формулировка цели ученика',
        'mode' => 'guide',
    ]);
    expect($independentLater->bindingRevision)->toBe($independent->bindingRevision);

    // Assignment branch: withdrawn assignment refuses silent fallback to independent study.
    $witness->assignments["{$schoolId}|{$assignmentId}"] = [
        'status' => 'withdrawn',
        'reason' => 'assignment_withdrawn_by_teacher',
        'school_id' => $schoolId,
        'assignment_id' => $assignmentId,
        'class_subject_id' => $classSubjectId,
        'class_id' => $classId,
        'group_id' => null,
        'topic_id' => 'topic-fractions',
        'entry_id' => 'entry-1',
        'assignment_revision' => 'asg-rev-2',
        'observed_at' => '2026-10-15T09:00:00.000000Z',
    ];

    expect(fn () => $service->prepare([
        'branch' => 'assignment',
        'actor_id' => $learnerId,
        'learner_id' => $learnerId,
        'school_id' => $schoolId,
        'assignment_id' => $assignmentId,
        'goal' => 'Решить домашнее задание',
        'mode' => 'practice',
    ]))->toThrow(DomainException::class, 'LESSON_ASSIGNMENT_UNAVAILABLE_NO_FALLBACK:assignment_withdrawn_by_teacher');
});
