<?php

declare(strict_types=1);

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Identity\Domain\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Notifications\Domain\Models\NotificationPreference;

return new class extends Migration
{
    public function up(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        $tableName = (new NotificationPreference)->getTable();

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->string('category', 30);
            $table->string('channel', 10);
            $table->boolean('is_enabled')->default(true);
            $table->timestampsTz();
            $table->unique(['user_id', 'category', 'channel']);
        });

        DB::statement("ALTER TABLE {$tableName} ADD CONSTRAINT ntf_preferences_crisis_inapp_enabled CHECK (NOT (category = 'crisis' AND channel = 'inapp' AND is_enabled = false))");
    }

    public function down(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        Schema::dropIfExists((new NotificationPreference)->getTable());
    }
};
