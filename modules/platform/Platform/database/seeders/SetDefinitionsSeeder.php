<?php

declare(strict_types=1);

namespace Platform\Database\Seeders;

use Illuminate\Database\Seeder;
use Platform\Infrastructure\Settings\SettingsCatalog;

final class SetDefinitionsSeeder extends Seeder
{
    public function run(): void
    {
        app(SettingsCatalog::class)->synchronize();
    }
}
