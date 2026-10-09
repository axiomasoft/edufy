<?php

declare(strict_types=1);

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Notifications\Domain\Models\NotificationDeliveryIntent;

return new class extends Migration
{
    public function up(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        $tableName = (new NotificationDeliveryIntent)->getTable();
        if (Schema::hasColumn($tableName, 'parent_visibility')) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table): void {
            $table->string('parent_visibility', 20)->nullable();
            $table->uuid('visibility_entity_id')->nullable();
        });
    }

    public function down(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        $tableName = (new NotificationDeliveryIntent)->getTable();
        if (! Schema::hasColumn($tableName, 'parent_visibility')) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table): void {
            $table->dropColumn(['parent_visibility', 'visibility_entity_id']);
        });
    }
};
