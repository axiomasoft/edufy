<?php

namespace Database\Seeders;

use AiCore\Database\Seeders\AiAgentsSeeder;
use Government\Database\Seeders\TerritoryReferenceSeeder;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            SetScopeLevelsSeeder::class,
            SetDefinitionsSeeder::class,
            AiAgentsSeeder::class,
            SchoolOrgScopeLevelsSeeder::class,
            TerritoryReferenceSeeder::class,
        ]);
    }
}
