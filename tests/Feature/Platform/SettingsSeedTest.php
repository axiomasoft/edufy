<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
});

it('seeds every resolvable canonical definition exactly once', function (): void {
    $definitions = SetDefinitionsSeeder::definitions();
    $keys = collect($definitions)->pluck('key');

    expect($definitions)->toHaveCount(126)
        ->and($keys)->not->toContain('msg.teacher_student_dm_min_age_years')
        ->and($keys->filter(fn (string $key): bool => str_starts_with($key, 'ai.agent_autonomy.')))->toHaveCount(9);

    app(TenantContext::class)->runPlatform(function () use ($definitions): void {
        $settings = app(SettingsPort::class);

        foreach ($definitions as $definition) {
            expect($settings->resolve(key: $definition['key']))->toEqual($definition['default_value']);
        }
    });

    $firstCount = DB::table('set_definitions')->count();
    $this->seed(SetDefinitionsSeeder::class);

    expect(DB::table('set_definitions')->count())->toBe($firstCount)
        ->and($firstCount)->toBe(126);
});

it('binds the Platform factory explicitly to its model', function (): void {
    expect(SetDefinition::factory()->make())->toBeInstanceOf(SetDefinition::class);
});
