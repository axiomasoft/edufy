<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Seeders;

use Illuminate\Database\Seeder;
use Platform\Database\Seeders\SetScopeLevelsSeeder;

final class SchoolOrgScopeLevelsSeeder extends Seeder
{
    public function run(): void
    {
        SetScopeLevelsSeeder::activateSchoolOrgCarriers();
    }
}
