<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Notifications\Domain\Detectors\CrisisFloorBreachDetector;
use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\NotificationPreference;
use Identity\Domain\Models\User;

uses(RefreshDatabase::class);

it('Inv54 detector turns red when the database crisis-floor check is physically removed', function (): void {
    $connection = DB::connection();
    $connection->beginTransaction();

    try {
        DB::statement('ALTER TABLE ntf_preferences DROP CONSTRAINT ntf_preferences_crisis_inapp_enabled');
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
