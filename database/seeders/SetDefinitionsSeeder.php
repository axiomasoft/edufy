<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Platform\Infrastructure\Settings\SettingsCatalog;

final class SetDefinitionsSeeder extends Seeder
{
    public function run(): void
    {
        app(SettingsCatalog::class)->synchronize();
    }

    /** @return list<array{key: string, category: string, value_type: string, default_value: mixed, scope_levels: list<string>, constraints: array<string, mixed>|null}> */
    public static function definitions(): array
    {
        return config('settings.definitions', []);
    }
}
