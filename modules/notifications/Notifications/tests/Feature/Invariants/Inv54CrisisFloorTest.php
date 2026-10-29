<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature\Invariants;

use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Detectors\CrisisFloorBreachDetector;
use Notifications\Domain\Models\NotificationPreference;

final class Inv54CrisisFloorTest extends ServiceTestCase
{
    protected function tearDown(): void
    {
        try {
            OwnerRuntimeFixture::restore();
            parent::tearDown();
        } finally {
            // Inv54 has no RefreshDatabase, so a prior case leaves the process flag set and the next
            // CommittedDatabase case skips migrate, then sees the planted notify owner of crisis.
            RefreshDatabaseState::$migrated = false;
        }
    }

    public function test_detector_turns_red_when_the_crisis_floor_constraint_is_physically_removed(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        DB::statement('ALTER TABLE ntf_preferences DROP CONSTRAINT ntf_preferences_crisis_inapp_enabled');
        DB::statement('DROP TRIGGER ntf_preferences_category_floor ON ntf_preferences');
        DB::table('ntf_categories')->insert([
            'id' => (string) Str::uuid7(), 'key' => NotificationCategory::Crisis->value, 'owner_module' => 'notify',
            'is_crisis_floor' => true, 'default_enabled' => true, 'allowed_channels' => json_encode(['inapp']),
            'description' => 'crisis', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        OwnerRuntimeFixture::connect();
        $preference = NotificationPreference::factory()->create([
            'user_id' => '01920000-0000-7000-8000-0000000000b1', 'category' => NotificationCategory::Crisis,
            'channel' => NotificationChannel::InApp, 'is_enabled' => false,
        ]);
        $this->assertSame([$preference->id], app(CrisisFloorBreachDetector::class)->preferenceIds());
    }
}
