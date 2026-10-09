<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Detectors\CrisisFloorBreachDetector;
use Notifications\Domain\Models\NotificationPreference;

uses(RefreshDatabase::class);

it('Inv54 detector turns red when the database crisis-floor check is physically removed', function (): void {
    $connection = DB::connection();
    $connection->beginTransaction();

    try {
        DB::statement('ALTER TABLE ntf_preferences DROP CONSTRAINT ntf_preferences_crisis_inapp_enabled');
        DB::statement('DROP TRIGGER ntf_preferences_category_floor ON ntf_preferences');
        $preference = NotificationPreference::factory()->create([
            'user_id' => User::factory()->create()->id,
            'category' => NotificationCategory::Crisis,
            'channel' => NotificationChannel::InApp,
            'is_enabled' => false,
        ]);

        expect(app(CrisisFloorBreachDetector::class)->preferenceIds())->toBe([$preference->id]);
    } finally {
        $connection->rollBack();
    }
});
