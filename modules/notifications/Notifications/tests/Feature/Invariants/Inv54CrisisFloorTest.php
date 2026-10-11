<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Detectors\CrisisFloorBreachDetector;
use Notifications\Domain\Models\NotificationPreference;

uses(RefreshDatabase::class);

it('Inv54 detector turns red when the database crisis-floor check is physically removed', function (): void {
    $connection = DB::connection();
    $connection->beginTransaction();

    try {
        DB::statement('CREATE SCHEMA IF NOT EXISTS identity');
        DB::statement('CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(uuid) RETURNS void LANGUAGE sql AS $$ SELECT NULL::void $$');
        DB::statement('ALTER TABLE ntf_preferences DROP CONSTRAINT ntf_preferences_crisis_inapp_enabled');
        DB::statement('DROP TRIGGER ntf_preferences_category_floor ON ntf_preferences');
        DB::table('ntf_categories')->insert([
            'id' => (string) Str::uuid7(),
            'key' => NotificationCategory::Crisis->value,
            'owner_module' => 'notify',
            'is_crisis_floor' => true,
            'default_enabled' => true,
            'allowed_channels' => json_encode(['inapp']),
            'description' => 'crisis',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $preference = NotificationPreference::factory()->create([
            'user_id' => (string) Str::uuid7(),
            'category' => NotificationCategory::Crisis,
            'channel' => NotificationChannel::InApp,
            'is_enabled' => false,
        ]);

        expect(app(CrisisFloorBreachDetector::class)->preferenceIds())->toBe([$preference->id]);
    } finally {
        $connection->rollBack();
    }
});
