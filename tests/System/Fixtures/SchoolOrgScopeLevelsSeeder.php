<?php

declare(strict_types=1);

namespace Tests\System\Fixtures;

use Illuminate\Database\Seeder;
use Platform\Database\Seeders\SetScopeLevelsSeeder;

/** Moved from module database/seeders in A2.5: cross-service demo/test fixture (pending:A5.1 system tests). */
final class SchoolOrgScopeLevelsSeeder extends Seeder
{
    public function run(): void
    {
        (new SetScopeLevelsSeeder)->run();
    }
}
