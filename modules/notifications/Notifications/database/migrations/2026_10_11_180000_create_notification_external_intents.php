<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Notifications\Domain\Models\NotificationExternalAuthorization;
use Notifications\Domain\Models\NotificationExternalIntent;
use Notifications\Infrastructure\Composition\NotificationsAdmission;

return new class extends Migration
{
    public function up(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        Schema::create((new NotificationExternalAuthorization)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('caller_service', 40);
            $table->string('authorization_ref', 255);
            $table->unsignedInteger('revision');
            $table->boolean('allowed');
            $table->timestampsTz();
            $table->unique(['caller_service', 'authorization_ref'], 'ntf_external_auth_caller_ref_unique');
        });
        Schema::create((new NotificationExternalIntent)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('caller_service', 40);
            $table->uuid('operation_id');
            $table->char('input_hash', 64);
            $table->string('delivery_key', 255);
            $table->string('category', 64);
            $table->string('authorization_ref', 255);
            $table->unsignedInteger('visibility_revision');
            $table->string('purpose', 255);
            $table->unsignedInteger('purpose_version');
            $table->jsonb('recipient_ids');
            $table->boolean('sensitive')->default(false);
            $table->string('state', 32)->default('pending');
            $table->uuid('provider_key')->nullable();
            $table->string('reason', 64)->nullable();
            $table->uuid('successor_of')->nullable();
            $table->timestampsTz();
            $table->unique(['caller_service', 'operation_id'], 'ntf_external_intents_operation_unique');
            $table->unique(['caller_service', 'delivery_key'], 'ntf_external_intents_delivery_unique');
            $table->index(['state', 'id'], 'ntf_external_intents_state_idx');
        });
    }

    public function down(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        $intents = (new NotificationExternalIntent)->getTable();
        if (Schema::hasTable($intents)) {
            $kept = DB::table($intents)->whereIn('state', ['pending', 'submitting', 'confirmed', 'uncertain', 'operator_needed'])->exists();
            if ($kept) {
                throw new LogicException('Откат не сбрасывает pending, uncertain или уже подтверждённую доставку.');
            }
        }
        Schema::dropIfExists($intents);
        Schema::dropIfExists((new NotificationExternalAuthorization)->getTable());
    }
};
