<?php

declare(strict_types=1);

require_once dirname(__DIR__, 6).'/tests/Support/ai-voice-fixtures.php';

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Services\AiDisclosureService;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);
    $this->seed(AiAgentsSeeder::class);
    app(EnsureTaskPartitions::class)->execute();
    config(['aicore.llm.driver' => 'fake']);
});

afterEach(function (): void {
    Carbon::setTestNow();
    app(TenantContext::class)->clear();
});

it('shows the disclosure before the first reply and again after fifteen minutes', function (): void {
    Carbon::setTestNow('2026-09-22 10:00:00');
    $fixture = voiceInteractiveFixture();
    $sessionId = startVoiceInteractiveSession($fixture);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($sessionId): void {
        $session = AiSession::query()->findOrFail($sessionId);
        expect($session->disclosure_shown_at)->toHaveCount(1);

        $first = app(AiDisclosureService::class)->releaseReply($session, 'Первая реплика');
        expect($first)->toBe('Первая реплика')
            ->and(AiSession::query()->findOrFail($sessionId)->disclosure_shown_at)->toHaveCount(1);

        Carbon::setTestNow('2026-09-22 10:14:59');
        app(AiDisclosureService::class)->releaseReply($session->fresh(), 'Ещё рано');
        expect(AiSession::query()->findOrFail($sessionId)->disclosure_shown_at)->toHaveCount(1);

        Carbon::setTestNow('2026-09-22 10:15:00');
        $second = app(AiDisclosureService::class)->releaseReply($session->fresh(), 'Повтор через 15 минут');
        expect($second)->toBe('Повтор через 15 минут')
            ->and(AiSession::query()->findOrFail($sessionId)->disclosure_shown_at)->toHaveCount(2);
    });
});
