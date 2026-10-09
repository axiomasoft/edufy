<?php

declare(strict_types=1);

use AiCore\Application\Compliance\CrossBorderInteractiveGate;
use AiCore\Application\Compliance\CrossBorderReport;
use AiCore\Application\Compliance\DispatchInteractiveTransfer;
use AiCore\Application\Compliance\RecordRknNotification;
use AiCore\Contracts\InteractiveTransferPort;
use AiCore\Domain\Compliance\Enums\AdequacyStatus;
use AiCore\Domain\Compliance\Enums\CrossBorderDenyReason;
use AiCore\Domain\Compliance\Enums\RknVerdict;
use AiCore\Domain\Compliance\RussianProductionCalendar;
use AiCore\Infrastructure\Compliance\RecordingInteractiveTransfer;
use Database\Seeders\SetDefinitionsSeeder;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);
    config()->set('aicore.interactive_adapters', [
        'fake_interactive_ru' => ['residency' => 'ru', 'kinds' => ['llm', 'stt', 'tts', 'avatar']],
        'fake_interactive_foreign' => ['residency' => 'foreign', 'kinds' => ['llm', 'stt', 'tts', 'avatar']],
    ]);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('refuses a foreign adapter when the recipient assessment is absent', function (): void {
    $fixture = crossBorderFixture();

    $decision = crossBorderAuthorize($fixture, asOf: new DateTimeImmutable('2026-09-22'));

    expect($decision->allowed)->toBeFalse()
        ->and($decision->reason)->toBe(CrossBorderDenyReason::MissingRecipient);
});

it('refuses a documented recipient when the RKN notification is absent', function (): void {
    $fixture = crossBorderFixture();
    crossBorderRecipient($fixture['actor'], AdequacyStatus::NonAdequate);

    $decision = crossBorderAuthorize($fixture, asOf: new DateTimeImmutable('2026-09-22'));

    expect($decision->reason)->toBe(CrossBorderDenyReason::MissingNotification);
});

it('refuses a non-adequate transfer while the ten-working-day review window is still open', function (): void {
    $fixture = crossBorderFixture();
    $recipient = crossBorderRecipient($fixture['actor'], AdequacyStatus::NonAdequate, dpa: true);
    crossBorderNotification($fixture['actor'], $recipient, new DateTimeImmutable('2026-09-21'), RknVerdict::Pending);
    crossBorderConsent($fixture);
    crossBorderEnable($fixture['school']);

    $decision = crossBorderAuthorize($fixture, asOf: new DateTimeImmutable('2026-09-22'));

    expect($decision->reason)->toBe(CrossBorderDenyReason::ReviewWindowOpen);
});

it('refuses a transfer after the review window when the verdict is restricted', function (): void {
    $fixture = crossBorderFixture();
    $recipient = crossBorderRecipient($fixture['actor'], AdequacyStatus::NonAdequate, dpa: true);
    crossBorderNotification($fixture['actor'], $recipient, new DateTimeImmutable('2026-08-03'), RknVerdict::Restricted);
    crossBorderConsent($fixture);
    crossBorderEnable($fixture['school']);

    $decision = crossBorderAuthorize($fixture, asOf: new DateTimeImmutable('2026-09-22'));

    expect($decision->reason)->toBe(CrossBorderDenyReason::VerdictBlocksTransfer);
});

it('refuses a transfer when the DPA does not prohibit model training', function (): void {
    $fixture = crossBorderFixture();
    $recipient = crossBorderRecipient($fixture['actor'], AdequacyStatus::NonAdequate, dpa: false);
    crossBorderNotification($fixture['actor'], $recipient, new DateTimeImmutable('2026-08-03'), RknVerdict::Allowed);
    crossBorderConsent($fixture);
    crossBorderEnable($fixture['school']);

    $decision = crossBorderAuthorize($fixture, asOf: new DateTimeImmutable('2026-09-22'));

    expect($decision->reason)->toBe(CrossBorderDenyReason::DpaDoesNotProhibitTraining);
});

it('refuses a non-adequate transfer without the representative cross-border consent', function (): void {
    $fixture = crossBorderFixture();
    $recipient = crossBorderRecipient($fixture['actor'], AdequacyStatus::NonAdequate, dpa: true);
    crossBorderNotification($fixture['actor'], $recipient, new DateTimeImmutable('2026-08-03'), RknVerdict::Allowed);
    crossBorderEnable($fixture['school']);

    $decision = crossBorderAuthorize($fixture, asOf: new DateTimeImmutable('2026-09-22'));

    expect($decision->reason)->toBe(CrossBorderDenyReason::MissingConsent);
});

it('refuses a complete dossier while the interactive cross-border switch is off', function (): void {
    $fixture = crossBorderFixture();
    crossBorderCompleteDossier($fixture);

    $decision = crossBorderAuthorize($fixture, asOf: new DateTimeImmutable('2026-09-22'));

    expect($decision->reason)->toBe(CrossBorderDenyReason::SwitchOff);
});

it('keeps the seven refusal reasons distinct', function (): void {
    expect(array_unique(array_map(
        static fn (CrossBorderDenyReason $reason): string => $reason->value,
        [
            CrossBorderDenyReason::MissingRecipient,
            CrossBorderDenyReason::MissingNotification,
            CrossBorderDenyReason::ReviewWindowOpen,
            CrossBorderDenyReason::VerdictBlocksTransfer,
            CrossBorderDenyReason::DpaDoesNotProhibitTraining,
            CrossBorderDenyReason::MissingConsent,
            CrossBorderDenyReason::SwitchOff,
        ],
    )))->toHaveCount(7);
});

it('stores the RKN deadline as ten production-calendar working days', function (): void {
    $fixture = crossBorderFixture();
    $recipient = crossBorderRecipient($fixture['actor'], AdequacyStatus::NonAdequate, dpa: true);
    $submitted = new DateTimeImmutable('2026-04-27');

    $notification = app(TenantContext::class)->runPlatform(
        fn () => app(RecordRknNotification::class)->execute(
            authorId: $fixture['actor']->id,
            recipientId: $recipient->id,
            purpose: 'Интерактивный диалог',
            legalBasis: 'ст. 12 152-ФЗ',
            subjectCategories: ['дети'],
            dataCategories: ['голос'],
            submittedAt: $submitted,
            verdict: RknVerdict::Pending,
            verdictAt: null,
            notes: null,
        ),
    );

    expect($notification->review_deadline->toDateString())->toBe('2026-05-13')
        ->and($notification->review_deadline->toDateString())->not->toBe($submitted->modify('+10 days')->format('Y-m-d'))
        ->and($notification->review_deadline->toDateString())->not->toBe($submitted->modify('+14 days')->format('Y-m-d'));
});

it('allows a complete non-adequate dossier when the switch is on and lists the assessment date', function (): void {
    $fixture = crossBorderFixture();
    crossBorderCompleteDossier($fixture, assessmentDate: '2026-08-01');
    crossBorderEnable($fixture['school']);

    $decision = app(TenantContext::class)->runForSchool(
        $fixture['school']->id,
        fn () => app(DispatchInteractiveTransfer::class)->execute(
            studentId: $fixture['student']->id,
            schoolId: $fixture['school']->id,
            adapterName: 'fake_interactive_foreign',
            kind: 'llm',
            body: 'Транскрипт урока',
            asOf: new DateTimeImmutable('2026-09-22'),
        ),
    );

    $calls = app(InteractiveTransferPort::class);
    expect($decision->allowed)->toBeTrue()
        ->and($calls)->toBeInstanceOf(RecordingInteractiveTransfer::class)
        ->and($calls->calls)->toHaveCount(1);

    app(TenantContext::class)->runPlatform(function (): void {
        expect(Artisan::call('ai:cross-border:report'))->toBe(0);
        $output = Artisan::output();
        expect($output)->toContain('2026-08-01')
            ->and($output)->toContain('ст. 12 152-ФЗ')
            ->and($output)->toContain('fake_interactive_foreign');
    });

    $rows = app(TenantContext::class)->runPlatform(fn (): array => app(CrossBorderReport::class)->execute());
    expect($rows)->not->toBeEmpty()
        ->and($rows[0]['assessment_date'])->toBe('2026-08-01')
        ->and($rows[0]['notifications'][0]['purpose'])->toBe('Интерактивный диалог');
});

it('does not let one school switch authorize another school', function (): void {
    $fixture = crossBorderFixture();
    $other = School::factory()->create();
    crossBorderCompleteDossier($fixture);
    crossBorderConsent([
        'school' => $other,
        'student' => $fixture['student'],
        'actor' => $fixture['actor'],
    ]);
    crossBorderEnable($fixture['school']);

    $allowed = app(TenantContext::class)->runForSchool(
        $fixture['school']->id,
        fn () => app(CrossBorderInteractiveGate::class)->authorize(
            studentId: $fixture['student']->id,
            schoolId: $fixture['school']->id,
            adapterName: 'fake_interactive_foreign',
            kind: 'llm',
            asOf: new DateTimeImmutable('2026-09-22'),
        ),
    );
    $denied = app(TenantContext::class)->runForSchool(
        $other->id,
        fn () => app(CrossBorderInteractiveGate::class)->authorize(
            studentId: $fixture['student']->id,
            schoolId: $other->id,
            adapterName: 'fake_interactive_foreign',
            kind: 'llm',
            asOf: new DateTimeImmutable('2026-09-22'),
        ),
    );

    expect($allowed->allowed)->toBeTrue()
        ->and($denied->reason)->toBe(CrossBorderDenyReason::SwitchOff);
});

it('allows a ru adapter without a foreign dossier', function (): void {
    $fixture = crossBorderFixture();

    $decision = app(TenantContext::class)->runForSchool(
        $fixture['school']->id,
        fn () => app(CrossBorderInteractiveGate::class)->authorize(
            studentId: $fixture['student']->id,
            schoolId: $fixture['school']->id,
            adapterName: 'fake_interactive_ru',
            kind: 'tts',
            asOf: new DateTimeImmutable('2026-09-22'),
        ),
    );

    expect($decision->allowed)->toBeTrue();
});

it('counts the May holiday span as production working days', function (): void {
    $deadline = app(RussianProductionCalendar::class)->addWorkingDays(
        submittedAt: new DateTimeImmutable('2026-04-27'),
        workingDays: 10,
    );

    expect($deadline->format('Y-m-d'))->toBe('2026-05-13')
        ->and(app(RussianProductionCalendar::class)->isWorkingDay(date: new DateTimeImmutable('2026-03-09')))->toBeFalse()
        ->and(app(RussianProductionCalendar::class)->isWorkingDay(date: new DateTimeImmutable('2026-05-11')))->toBeFalse()
        ->and(app(RussianProductionCalendar::class)->isWorkingDay(date: new DateTimeImmutable('2026-01-09')))->toBeFalse();
});
