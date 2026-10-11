<?php

declare(strict_types=1);

use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\VlmTriggerType;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Domain\Sessions\Guards\SocraticPromptContract;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use LogicException;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/interactive-support.php';

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

describe('AiCoreInvariants inv 60', function (): void {
    it('keeps the three socratic arms and finds no unguarded solution', function (): void {
        $contract = new SocraticPromptContract;
        $prompt = $contract->apply(prompt: 'Тема урока');
        expect($prompt)->toContain(SocraticPromptContract::DIRECTIVE)
            ->and(fn () => $contract->assertSatisfied(prompt: 'без директивы'))->toThrow(LogicException::class);

        $guard = new SocraticOutputGuard;
        foreach (['math_complete.json', 'code_complete.json', 'essay_complete.json'] as $fixture) {
            $payload = json_decode((string) file_get_contents(base_path('tests/Fixtures/Eval/tutor/'.$fixture)), true, flags: JSON_THROW_ON_ERROR);
            expect($guard->guard(output: $payload['output'])['hit'])->toBeTrue();
        }

        expect(Artisan::call('ai:eval:tutor'))->toBe(0)
            ->and(interactiveUnguardedSolutions())->toBe(0);
    });

    it('negative ritual: an unguarded stored solution is visible to the detector', function (): void {
        $school = School::factory()->create();
        $student = User::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): void {
            $session = AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Active,
                'realtime_media_mode' => 'library_assist',
                'started_at' => now(),
            ]);
            $guarded = (new SocraticOutputGuard)->guard(output: [
                'answer' => 'Шаг 1: перенесём. x = 4. Ответ: 4.',
            ]);
            AiVlmResult::query()->create([
                'ai_session_id' => $session->id,
                'triggered_at' => now(),
                'trigger_type' => VlmTriggerType::Manual,
                'current_step' => $guarded['output']['message'],
                'pedagogy_tag' => 'socratic_guard_hit',
            ]);

            expect($guarded['hit'])->toBeTrue()
                ->and(interactiveUnguardedSolutions())->toBe(0);

            AiVlmResult::query()->create([
                'ai_session_id' => $session->id,
                'triggered_at' => now(),
                'trigger_type' => VlmTriggerType::Manual,
                'current_step' => 'Шаг 1: x = 9. Ответ: 9.',
                'pedagogy_tag' => 'socratic_hint',
            ]);
        });

        expect(interactiveUnguardedSolutions())->toBe(1);
    });
});
