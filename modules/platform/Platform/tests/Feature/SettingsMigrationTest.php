<?php

declare(strict_types=1);

namespace Platform\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;
use SchoolOrg\Domain\Models\School;
use Tests\Support\TestResourceGuard;
use Tests\TestCase;

final class SettingsMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_apply_rollback_apply_preserves_legacy_ids_values_and_schools(): void
    {
        $this->assertSame(TestResourceGuard::databaseName(), DB::connection()->getDatabaseName());
        $settingsMigrations = [
            'modules/platform/Platform/database/migrations/2026_09_14_051000_extend_settings_value_contracts.php',
            'modules/government/Government/database/migrations/2026_09_14_051010_create_settings_territories.php',
            'modules/school/SchoolOrg/database/migrations/2026_09_14_051020_add_school_territory.php',
        ];
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $settingsMigrations, '--force' => true]));
        $this->assertFalse(Schema::hasColumn('set_values', 'revision'));
        $school = School::factory()->create();
        $this->seed(SetScopeLevelsSeeder::class);
        $definition = SetDefinition::factory()->create(['value_type' => 'int', 'default_value' => 200, 'scope_levels' => []]);
        $id = (string) Str::uuid7();
        // Simulate a pre-upgrade row through PDO, deliberately below the application guard.
        DB::connection()->getPdo()->prepare("INSERT INTO set_values (id, definition_key, scope_level, scope_type, scope_id, value, created_at, updated_at) VALUES (?, ?, 'platform', NULL, NULL, '300', now(), now())")
            ->execute([$id, $definition->key]);
        foreach ([1, 2] as $iteration) {
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
            $this->assertSame($school->id, School::query()->findOrFail($school->id)->id);
            app(TenantContext::class)->runPlatform(fn () => $this->assertSame(300, app(SettingsPort::class)->resolve(key: $definition->key)));
            $this->assertSame($definition->id, SetDefinition::query()->where('key', $definition->key)->value('id'));
            if ($iteration === 1) {
                $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $settingsMigrations, '--force' => true]));
                $this->assertFalse(Schema::hasTable('org_countries'));
            }
        }
    }
}
