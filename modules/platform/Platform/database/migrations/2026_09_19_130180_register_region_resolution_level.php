<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Platform\Domain\Models\SetScopeLevel;
use Platform\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        if (! Schema::hasTable('set_scope_levels')) {
            return;
        }

        SetScopeLevel::query()->updateOrCreate(
            attributes: ['key' => 'region'],
            values: [
                'precedence' => 70,
                'carrier_table' => 'org_regions',
                'owner_module' => 'gov',
                'resolvers' => ['set', 'kb'],
                'description' => 'Географическое множество школ',
                'is_active' => true,
            ],
        );
    }

    public function down(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        if (! Schema::hasTable('set_scope_levels')) {
            return;
        }

        SetScopeLevel::query()->where('key', 'region')->update(['is_active' => false]);
    }
};
