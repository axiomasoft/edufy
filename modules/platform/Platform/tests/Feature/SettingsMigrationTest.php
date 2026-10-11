<?php

declare(strict_types=1);

namespace Platform\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;
use Tests\TestCase;

final class SettingsMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_apply_rollback_apply_preserves_legacy_ids_values_and_schools(): void
    {
        $this->assertSame(TestResourceGuard::databaseName(), DB::connection()->getDatabaseName());
        $path = 'vendor/edufy/platform/database/migrations/2026_09_14_051000_extend_settings_value_contracts.php';
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]));
        $this->assertFalse(Schema::hasColumn('set_values', 'revision'));
        $this->seed(SetScopeLevelsSeeder::class);
        $definition = SetDefinition::factory()->create(['value_type' => 'int', 'default_value' => 200, 'scope_levels' => []]);
        $id = (string) Str::uuid7();
        DB::connection()->getPdo()->prepare("INSERT INTO set_values (id, definition_key, scope_level, scope_type, scope_id, value, created_at, updated_at) VALUES (?, ?, 'platform', NULL, NULL, '300', now(), now())")
            ->execute([$id, $definition->key]);
        foreach ([1, 2] as $iteration) {
            $this->assertSame(0, Artisan::call('migrate', ['--path' => $path, '--force' => true]));
            app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->assertSame(300, app(SettingsPort::class)->resolve(key: $definition->key)));
            $this->assertSame($definition->id, SetDefinition::query()->where('key', $definition->key)->value('id'));
            $this->assertSame($id, DB::table('set_values')->where('definition_key', $definition->key)->value('id'));
            if ($iteration === 1) {
                $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]));
                $this->assertFalse(Schema::hasColumn('set_values', 'revision'));
            }
        }
    }
}
