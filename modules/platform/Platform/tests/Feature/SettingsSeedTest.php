<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;
use Tests\TestCase;

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
});

it('seeds every resolvable canonical definition exactly once', function (): void {
    /** @var TestCase $this */
    $definitions = SetDefinitionsSeeder::definitions();
    $keys = array_column($definitions, 'key');

    expect($definitions)->toHaveCount(128)
        ->and($keys)->not->toContain('msg.teacher_student_dm_min_age_years')
        ->and(array_filter($keys, fn (string $key): bool => str_starts_with($key, 'ai.agent_autonomy.')))->toHaveCount(9);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($definitions): void {
        $settings = app(SettingsPort::class);

        foreach ($definitions as $definition) {
            expect($settings->resolve(key: $definition['key']))->toEqual($definition['default_value']);
        }
    });

    $firstCount = DB::table('set_definitions')->count();
    $this->seed(SetDefinitionsSeeder::class);

    expect(DB::table('set_definitions')->count())->toBe($firstCount)
        ->and($firstCount)->toBe(128);
});

it('binds the Platform factory explicitly to its model', function (): void {
    expect(SetDefinition::factory()->make())->toBeInstanceOf(SetDefinition::class);
});
