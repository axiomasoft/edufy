<?php

declare(strict_types=1);

use AiCore\Application\Compliance\CrossBorderDecision;
use AiCore\Application\Compliance\CrossBorderInteractiveGate;
use AiCore\Application\Compliance\RecordRknNotification;
use AiCore\Application\Compliance\RegisterRecipientAssessment;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Domain\Compliance\Enums\AdequacyStatus;
use AiCore\Domain\Compliance\Enums\RknVerdict;
use AiCore\Domain\Compliance\Models\AiCrossBorderRecipient;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use SchoolOrg\Domain\Models\School;

/** @return array{school: School, student: User, actor: User} */
function crossBorderFixture(): array
{
    return [
        'school' => School::factory()->create(),
        'student' => User::factory()->create(),
        'actor' => User::factory()->create(),
    ];
}

/** @param array{school: School, student: User, actor: User} $fixture */
function crossBorderAuthorize(array $fixture, DateTimeImmutable $asOf): CrossBorderDecision
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => app(CrossBorderInteractiveGate::class)->authorize(
        studentId: $fixture['student']->id,
        schoolId: $fixture['school']->id,
        adapterName: 'fake_interactive_foreign',
        kind: 'llm',
        asOf: $asOf,
    ));
}

function crossBorderRecipient(User $author, AdequacyStatus $status, bool $dpa = false, string $assessmentDate = '2026-08-01'): AiCrossBorderRecipient
{
    return app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => app(RegisterRecipientAssessment::class)->execute(
            authorId: $author->id,
            providerAdapter: 'fake_interactive_foreign',
            recipientName: 'Foreign Tutor',
            recipientAddress: '1 Market Street',
            recipientContacts: ['email' => 'dpo@example.test'],
            processingCountries: ['US'],
            adequacyStatus: $status,
            assessmentDate: new DateTimeImmutable($assessmentDate),
            protectionMeasures: 'Шифрование канала и запрет хранения сверх сессии.',
            terminationConditions: 'Расторжение при запрете РКН.',
            dpaReference: $dpa ? 'DPA-2026-14' : null,
            dpaSignedAt: $dpa ? new DateTimeImmutable('2026-07-01') : null,
            prohibitsModelTraining: $dpa,
        ),
    );
}

function crossBorderNotification(User $author, AiCrossBorderRecipient $recipient, DateTimeImmutable $submittedAt, RknVerdict $verdict): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => app(RecordRknNotification::class)->execute(
            authorId: $author->id,
            recipientId: $recipient->id,
            purpose: 'Интерактивный диалог',
            legalBasis: 'ст. 12 152-ФЗ',
            subjectCategories: ['дети'],
            dataCategories: ['голос', 'транскрипт'],
            submittedAt: $submittedAt,
            verdict: $verdict,
            verdictAt: $verdict === RknVerdict::Pending ? null : $submittedAt,
            notes: null,
        ),
    );
}

/** @param array{school: School, student: User, actor: User} $fixture */
function crossBorderConsent(array $fixture): void
{
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        Consent::factory()->create([
            'parent_id' => $fixture['actor']->id,
            'student_id' => $fixture['student']->id,
            'school_id' => $fixture['school']->id,
            'type' => CrossBorderInteractiveGate::CONSENT_TYPE,
            'granted' => true,
        ]);
    });
}

function crossBorderEnable(School $school): void
{
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        app(SettingsPort::class)->put(
            key: CrossBorderInteractiveGate::SWITCH_KEY,
            level: 'school',
            scopeId: $school->id,
            value: true,
        );
    });
}

/** @param array{school: School, student: User, actor: User} $fixture */
function crossBorderCompleteDossier(array $fixture, string $assessmentDate = '2026-08-01'): void
{
    $recipient = crossBorderRecipient($fixture['actor'], AdequacyStatus::NonAdequate, dpa: true, assessmentDate: $assessmentDate);
    crossBorderNotification($fixture['actor'], $recipient, new DateTimeImmutable('2026-08-03'), RknVerdict::Allowed);
    crossBorderConsent($fixture);
}
