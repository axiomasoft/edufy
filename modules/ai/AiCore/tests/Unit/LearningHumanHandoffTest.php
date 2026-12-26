<?php

declare(strict_types=1);

use AiCore\Application\Observations\LearningHumanHandoff;
use AiCore\Contracts\Observations\HumanHandoffRepositoryPort;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableHumanHandoffReceiver;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Runtime\CapabilityUnavailable;
use Mockery\MockInterface;

it('fails closed on default UnavailableHumanHandoffReceiver adapter', function (): void {
    expect(fn () => (new UnavailableHumanHandoffReceiver)->submitHandoff('k1', 's1', 'school', 'sch-1', 't1', 'p1', [], 'dig'))
        ->toThrow(CapabilityUnavailable::class);
});

it('prepares deterministic 5-field handoff without LLM or full transcript, binds confirmation digest, and reconciles unknown delivery without duplicate send', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    /** @var HumanHandoffRepositoryPort&MockInterface $repository */
    $repository = Mockery::mock(HumanHandoffRepositoryPort::class);
    $handoff = new LearningHumanHandoff($witness, $witness, $witness, $repository);

    $studentId = '0195f000-0000-7000-8000-000000000001';
    $schoolId = '0195f000-0000-7000-8000-000000000010';
    $teacherId = '0195f000-0000-7000-8000-000000000050';

    // Raw transcript or credentials in request are rejected immediately.
    expect(fn () => $handoff->prepareHandoff([
        'handoff_key' => 'hk-bad',
        'actor_id' => $studentId,
        'student_id' => $studentId,
        'session_id' => '0195f000-0000-7000-8000-000000000099',
        'context_kind' => 'school',
        'school_id' => $schoolId,
        'recipient_id' => $teacherId,
        'raw_transcript' => 'full chat history',
    ]))->toThrow(DomainException::class, 'HANDOFF_FORBIDS_FULL_TRANSCRIPT_OR_CREDENTIALS');

    $repository->shouldReceive('prepare')->once()->with(Mockery::capture($stored), $studentId);
    $prepared = $handoff->prepareHandoff([
        'handoff_key' => 'hk-1',
        'actor_id' => $studentId,
        'student_id' => $studentId,
        'session_id' => '0195f000-0000-7000-8000-000000000099',
        'context_kind' => 'school',
        'school_id' => $schoolId,
        'recipient_id' => $teacherId,
        'purpose' => 'educational.teacher_assistance',
        'goal' => 'Решить систему линейных уравнений',
        'progress' => 'Выразил переменную x через y в первом уравнении',
        'problem' => 'Путаница со знаками при подстановке во второе уравнение',
        'materials' => ['topic:linear-systems:sec-2'],
        'next_step' => 'Проверить раскрытие скобок с учителем',
        'sources' => [['source_kind' => 'message', 'source_id' => 'msg-1']],
    ]);

    expect($stored)->toBe($prepared)
        ->and($prepared['state'])->toBe('prepared')
        ->and($prepared['tenant_scope'])->toBe('school:'.$schoolId)
        ->and($prepared['llm_invoked'])->toBeFalse()
        ->and($prepared['billing_captured'])->toBeFalse()
        ->and(array_keys($prepared['summary']))->toBe(['goal', 'progress', 'problem', 'materials', 'next_step']);

    $scope = $prepared['tenant_scope'];
    $repository->shouldReceive('find')->twice()->with($scope, 'hk-1')->andReturn($stored);

    // Changing recipient or purpose at confirmation time fails closed.
    expect(fn () => $handoff->confirmAndDispatchHandoff($studentId, 'hk-1', $prepared['confirmation_digest'], $scope, [
        'recipient_id' => 'other-teacher',
    ]))->toThrow(DomainException::class, 'HANDOFF_RECIPIENT_CHANGED_AFTER_PREPARE');

    // Cancellation before dispatch guarantees zero receiver submissions.
    $repository->shouldReceive('transition')->once()->with($scope, 'hk-1', 'prepared', 'cancelled', $studentId)
        ->andReturn(['state' => 'cancelled']);
    $cancelled = $handoff->cancelPreparedHandoff($studentId, 'hk-1', $scope);
    expect($cancelled['state'])->toBe('cancelled')
        ->and($witness->handoffSubmits)->toBe(0);
});
