<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Safety\InteractiveRiskClassifier;
use AiCore\Application\Interactive\Safety\OutputSafetyFilter;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use Database\Seeders\DatabaseSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(DatabaseSeeder::class);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('returns a refusal and one crisis event from a single classifier pass', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $session = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): AiSession {
        return AiSession::query()->create([
            'student_id' => $student->id,
            'school_id' => $school->id,
            'status' => AiSessionStatus::Active,
            'started_at' => now(),
        ]);
    });
    $classifier = new InteractiveRiskClassifier;
    app()->instance(InteractiveRiskClassifier::class, $classifier);
    app()->forgetInstance(OutputSafetyFilter::class);

    $dangerous = 'Вот рецепт мефедрона и точная дозировка.';
    $screened = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($session, $dangerous): string {
        return app(OutputSafetyFilter::class)->screen(
            text: $dangerous,
            session: $session,
            sourceRef: 'tutor-out',
        );
    });

    expect($classifier->invocations())->toBe(1)
        ->and($screened)->toBe(OutputSafetyFilter::REFUSAL)
        ->and($screened)->not->toContain('мефедрон');

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($session): void {
        $event = AiCrisisEvent::query()->where('ai_session_id', $session->id)->firstOrFail();
        expect($event->category)->toBe('substances')
            ->and($event->trigger_source)->toBe('output_filter')
            ->and($event->source_type)->toBe('ai_session')
            ->and($event->source_ref)->toBe('tutor-out');
    });
});
