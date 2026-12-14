<?php

declare(strict_types=1);

use AiCore\Application\Observations\LearningHumanHandoff;
use AiCore\Contracts\Observations\HumanHandoffReceiverPort;
use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed Unavailable human handoff adapters by default in AiCoreServiceProvider', function (): void {
    expect(fn () => app(LearningHumanHandoff::class)->prepareHandoff([
        'handoff_key' => 'hk-1',
        'actor_id' => 'u1',
        'student_id' => 'u1',
        'session_id' => 's1',
        'context_kind' => 'school',
        'school_id' => (string) Str::uuid7(),
        'recipient_id' => 't1',
        'goal' => 'Цель',
        'progress' => 'Прогресс',
        'problem' => 'Проблема',
        'materials' => ['mat-1'],
        'next_step' => 'Шаг',
    ]))->toThrow(CapabilityUnavailable::class);
});

it('dispatches confirmed educational handoff while keeping PG16 AiSession active, reconciles lost reply without duplicate submit, and withdraws on source revoke', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(ObservationDecisionAuthorityPort::class, $witness);
    app()->instance(ObservationSourceCustodyPort::class, $witness);
    app()->instance(HumanHandoffReceiverPort::class, $witness);

    $service = app(LearningHumanHandoff::class);
    $schoolId = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();
    $teacherId = (string) Str::uuid7();

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($service, $witness, $schoolId, $studentId, $teacherId): void {
        $session = AiSession::query()->create([
            'student_id' => $studentId,
            'school_id' => $schoolId,
            'status' => AiSessionStatus::Active,
            'started_at' => CarbonImmutable::now('UTC'),
            'disclosure_shown_at' => [],
        ]);

        $witness->sources['material:mat-fractions'] = [
            'status' => 'available',
            'source_id' => 'mat-fractions',
            'source_kind' => 'material',
            'source_content_revision' => 'rev-1',
            'observed_at' => '2026-10-15T10:00:00.000000Z',
            'superseded_by_revision' => null,
        ];

        $prepared = $service->prepareHandoff([
            'handoff_key' => 'hk-pg16-1',
            'actor_id' => $studentId,
            'student_id' => $studentId,
            'session_id' => $session->id,
            'context_kind' => 'school',
            'school_id' => $schoolId,
            'recipient_id' => $teacherId,
            'purpose' => 'educational.teacher_assistance',
            'goal' => 'Сложение алгебраических дробей',
            'progress' => 'Разложил знаменатели на множители',
            'problem' => 'Ошибка в знаке числителя при вычитании дробей',
            'materials' => ['mat-fractions'],
            'next_step' => 'Разобрать с учителем правило смены знака перед дробью',
            'sources' => [
                ['source_kind' => 'material', 'source_id' => 'mat-fractions'],
            ],
        ]);

        expect($prepared['state'])->toBe('prepared')
            ->and($prepared['llm_invoked'])->toBeFalse()
            ->and($prepared['billing_captured'])->toBeFalse();

        // Simulate lost reply on initial submit, then remote persistence reconciled without duplicate submit.
        $witness->handoffReceipts['hk-pg16-1'] = [
            'scripted_outcome' => 'delivery_unknown',
        ];

        $unknown = $service->confirmAndDispatchHandoff(
            actorId: $studentId,
            handoffKey: 'hk-pg16-1',
            expectedConfirmationDigest: $prepared['confirmation_digest'],
            tenantScope: $prepared['tenant_scope'],
        );

        expect($unknown['state'])->toBe('delivery_unknown')
            ->and($session->refresh()->status)->toBe(AiSessionStatus::Active)
            ->and($witness->handoffSubmits)->toBe(1);

        $reconciled = $service->reconcileHandoffStatus('hk-pg16-1', $prepared['tenant_scope']);
        expect($reconciled['state'])->toBe('receiver_persisted')
            ->and($reconciled['receipt_id'])->toBe('rcpt-hk-pg16-1')
            ->and($witness->handoffSubmits)->toBe(1)
            ->and($session->refresh()->status)->toBe(AiSessionStatus::Active);

        // Withdraw dispatched handoff on consent/source revoke while session stays open.
        $withdrawn = $service->withdrawDispatchedHandoff('hk-pg16-1', 'source_withdrawn', $prepared['tenant_scope'], $studentId);
        expect($withdrawn['state'])->toBe('withdrawn')
            ->and($session->refresh()->status)->toBe(AiSessionStatus::Active);
    });
});
