<?php

declare(strict_types=1);

use AiCore\Contracts\AgentRegistry;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiAgent;
use AiCore\Tests\Support\AiPolicy;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

it('forbids direct reads of ai_agents.autonomy outside persistence layers', function (): void {
    $allowlist = [
        'src/Domain/Models/AiAgent.php',
    ];

    $violations = [];
    $module = dirname(__DIR__, 3);
    $scanned = 0;
    foreach (File::allFiles($module.'/src') as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $scanned++;
        $path = str_replace($module.'/', '', $file->getPathname());
        if (in_array($path, $allowlist, true) || str_contains($path, '/database/migrations/')) {
            continue;
        }

        $source = File::get($file->getPathname());
        if (preg_match('/->autonomy\b|\'autonomy\'\s*=>|\[\s*\'autonomy\'\s*\]/', $source) === 1
            && str_contains($source, 'AiAgent')) {
            $violations[] = $path;
        }
    }

    expect($scanned)->toBeGreaterThan(0)->and($violations)->toBe([]);
});

it('requires every registered agent definition to expose a configured api capability slug', function (): void {
    $capabilities = config('aicore.api_capabilities');

    foreach (app(AgentRegistry::class)->all() as $definition) {
        expect($capabilities)->toContain($definition->capabilitySlug);
    }
});

describe('registry persistence', function (): void {
    uses(RefreshDatabase::class);

    beforeEach(function (): void {
        AiPolicy::forPlatform();
        /** @var ServiceTestCase $this */
        $this->seed(AiAgentsSeeder::class);
    });

    it('keeps ai_agents rows aligned with the in-memory agent registry in both directions', function (): void {
        $registryCodes = collect(app(AgentRegistry::class)->all())->pluck('code')->sort()->values()->all();
        $databaseCodes = AiAgent::query()->orderBy('code')->pluck('code')->all();

        expect($registryCodes)->toHaveCount(count(AgentCode::cases()))
            ->and($databaseCodes)->toBe($registryCodes);
    });
});
