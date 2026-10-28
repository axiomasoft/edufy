<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Validation\ValidationException;
use Platform\Application\Settings\SettingsCatalog;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;

use function Platform\Tests\Support\bindMovedSettingsRepository;

require_once __DIR__.'/../Support/SettingsBindings.php';

// Owning successor of AiPersonalDataLifecycleTest's original settings predicate; no AI import or policy change.
it('rejects zero AI task and prescreen retention days through the canonical Platform catalog and writer', function (): void {
    bindMovedSettingsRepository();
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $settings = app(SettingsPort::class);
        $catalog = app(SettingsCatalog::class);
        foreach (['privacy.ai_task_retention_days' => 90, 'privacy.ai_prescreen_retention_days' => 180] as $key => $default) {
            expect($catalog->definition(key: $key)->constraints['min'] ?? null)->toBe(1);
            expect(fn () => $settings->put(key: $key, level: 'platform', scopeId: null, value: 0))->toThrow(ValidationException::class);
            expect($settings->resolve(key: $key))->toBe($default);
        }
    });
});
