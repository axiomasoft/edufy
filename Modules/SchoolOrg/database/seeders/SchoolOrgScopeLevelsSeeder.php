<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Seeders;

use Illuminate\Database\Seeder;
use Platform\Domain\Models\SetScopeLevel;

final class SchoolOrgScopeLevelsSeeder extends Seeder
{
    public function run(): void
    {
        SetScopeLevel::query()
            ->whereIn(column: 'key', values: ['school', 'class', 'class_subject', 'network', 'school_type'])
            ->update(values: ['is_active' => true]);
    }
}
