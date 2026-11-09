<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Notifications\Domain\Models\NotificationExternalIntent;
use Notifications\Infrastructure\Composition\NotificationsAdmission;

return new class extends Migration
{
    public function up(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        if (Schema::hasColumn((new NotificationExternalIntent)->getTable(), 'recipient_results')) {
            return;
        }
        Schema::table((new NotificationExternalIntent)->getTable(), function (Blueprint $table): void {
            $table->jsonb('recipient_results')->default('{}');
        });
    }

    public function down(): void
    {
        // Compatible old workers ignore the added column. Retain its durable outcomes on rollback.
        NotificationsAdmission::require('notifications.migrations.execute');
    }
};
