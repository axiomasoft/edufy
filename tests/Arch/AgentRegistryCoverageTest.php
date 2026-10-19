<?php

declare(strict_types=1);

use AiCore\Contracts\AgentRegistry;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Models\AiAgent;
use Database\Seeders\SetDefinitionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Platform\Database\Seeders\SetScopeLevelsSeeder;

it('forbids direct reads of ai_agents.autonomy outside persistence layers', function (): void {
    $allowlist = [
        'modules/ai/AiCore/src/Domain/Models/AiAgent.php',
        'modules/ai/AiCore/database/factories/AiAgentFactory.php',
        'modules/ai/AiCore/database/seeders/AiAgentsSeeder.php',
    ];

    $violations = [];
    foreach (File::allFiles(base_path('Modules')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $path = str_replace(base_path().'/', '', $file->getPathname());
        if (in_array($path, $allowlist, true) || str_contains($path, '/database/migrations/')) {
            continue;
        }

        $source = File::get($file->getPathname());
        if (preg_match('/->autonomy\b|\'autonomy\'\s*=>|\[\s*\'autonomy\'\s*\]/', $source) === 1
            && str_contains($source, 'AiAgent')) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('requires every registered agent definition to expose a configured api capability slug', function (): void {
    $capabilities = config('az-guard.api_capabilities');

    foreach (app(AgentRegistry::class)->all() as $definition) {
        expect($capabilities)->toContain($definition->capabilitySlug);
    }
});

describe('registry persistence', function (): void {
    uses(RefreshDatabase::class);

    beforeEach(function (): void {
        $this->seed(SetScopeLevelsSeeder::class);
        $this->seed(SetDefinitionsSeeder::class);
        $this->seed(AiAgentsSeeder::class);
    });

    it('keeps ai_agents rows aligned with the in-memory agent registry in both directions', function (): void {
        $registryCodes = collect(app(AgentRegistry::class)->all())->pluck('code')->sort()->values()->all();
        $databaseCodes = AiAgent::query()->orderBy('code')->pluck('code')->all();

        expect($registryCodes)->toHaveCount(14)
            ->and($databaseCodes)->toBe($registryCodes);
    });
});
