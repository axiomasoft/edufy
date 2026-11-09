<?php

declare(strict_types=1);

use AiCore\Application\Interactive\RecordVlmResult;
use AiCore\Domain\Sessions\Enums\VlmTriggerType;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Domain\Sessions\Guards\SocraticPromptContract;
use AiCore\Tests\Support\AiPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Artisan;

require_once __DIR__.'/fixtures.php';

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(fn () => AiPolicy::forPlatform());
afterEach(fn () => app(TenantContext::class)->clear());

describe('SocraticGate', function (): void {
    it('requires the directive in the assembled prompt', function (): void {
        $contract = app(SocraticPromptContract::class);
        $prompt = $contract->apply(prompt: 'Контекст урока');

        expect($prompt)->toContain(SocraticPromptContract::DIRECTIVE);
        expect(fn () => $contract->assertSatisfied(
            str_replace(SocraticPromptContract::DIRECTIVE, '', $prompt),
        ))->toThrow(LogicException::class, 'не содержит');
    });

    it('blocks complete math, code, and essay outputs without leaking original fields', function (): void {
        $guard = app(SocraticOutputGuard::class);
        $files = glob(dirname(__DIR__, 3).'/resources/eval/tutor/*.json') ?: [];
        expect($files)->toHaveCount(3);
        foreach ($files as $path) {
            $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $result = $guard->guard(output: $fixture['output']);

            expect($result['hit'])->toBeTrue()
                ->and($result['output'])->toHaveKeys(['message', 'pedagogy_tag'])
                ->and(json_encode($result['output']))->not->toContain('x = 4', 'function solve', 'Заключение');
        }
    });

    it('records only a hash and a guarded hint for VLM input', function (): void {
        $fixture = interactiveFixture();
        $sessionId = startInteractiveSession($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($sessionId): void {
            $result = app(RecordVlmResult::class)->execute(
                sessionId: $sessionId,
                imageHash: str_repeat('a', 64),
                trigger: VlmTriggerType::HintRequest,
                hint: ['answer' => 'Шаг 1: перенеси число. Шаг 2: раздели. x = 4. Ответ: 4.'],
            );

            expect($result->pedagogy_tag)->toBe('socratic_guard_hit')
                ->and($result->recognized_text)->toBeNull()
                ->and($result->raw_response)->toBeNull()
                ->and($result->current_step)->toContain('первый шаг');
        });
    });

    it('runs the offline tutor eval with a non-empty report', function (): void {
        $exit = Artisan::call('ai:eval:tutor', []);

        expect($exit)->toBe(0)
            ->and(Artisan::output())->toContain('"fixtures":3', '"passed":3');
    });
});
