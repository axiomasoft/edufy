<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Notifications\Domain\Models\NotificationPartitionStep;
use Notifications\Infrastructure\Composition\NotificationsAdmission;

return new class extends Migration
{
    public function up(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        Schema::create((new NotificationPartitionStep)->getTable(), function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('parent_table', 63);
            $table->string('partition_name', 63);
            $table->bigInteger('relation_oid');
            $table->timestampTz('lower_bound');
            $table->timestampTz('upper_bound');
            $table->string('status', 15)->default('attached');
            $table->timestampsTz();
            $table->unique(['parent_table', 'partition_name', 'relation_oid']);
        });
        DB::statement("ALTER TABLE notification_partition_steps ADD CONSTRAINT notification_partition_steps_state CHECK (status IN ('attached','detaching','detached','dropped'))");
        DB::statement('ALTER TABLE notification_partition_steps ADD CONSTRAINT notification_partition_steps_bounds CHECK (lower_bound < upper_bound)');
    }

    public function down(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        Schema::dropIfExists((new NotificationPartitionStep)->getTable());
    }
};
