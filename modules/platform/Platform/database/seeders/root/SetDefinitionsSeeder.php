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

    /** @return list<array<string, mixed>> */
    public static function definitions(): array
    {
        $definitions = config('settings.definitions', []);

        return is_array($definitions) ? array_values($definitions) : [];
    }
}
