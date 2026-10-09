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
        Schema::create((new NotificationDeliveryIntent)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('recipient_id');
            $table->uuid('notification_id');
            $table->timestampTz('notification_created_at');
            $table->uuid('school_id')->nullable()->index();
            $table->string('school_key', 40);
            $table->string('channel', 10);
            $table->timestampTz('window_starts_at');
            $table->timestampTz('window_ends_at');
            $table->timestampTz('due_at');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('claimed_at')->nullable();
            $table->uuid('claim_token')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->string('driver_ack', 100)->nullable();
            $table->timestampsTz();
            $table->unique(['recipient_id', 'school_key', 'window_starts_at', 'window_ends_at', 'channel'], 'ntf_delivery_intents_window_channel_unique');
            $table->index(['status', 'due_at', 'id'], 'ntf_delivery_intents_ready_idx');
        });
    }

    public function down(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        Schema::dropIfExists((new NotificationDeliveryIntent)->getTable());
    }
};
