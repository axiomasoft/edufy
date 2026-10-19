<?php

declare(strict_types=1);

use Files\Domain\Models\UploadIntent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new UploadIntent)->getTable(), function (Blueprint $table): void {
            // Existing raw-UUID receipts remain identifiable without mutating their immutable custody rows.
            $table->uuid('operation_id')->nullable();
            $table->unique(['caller_service', 'operation_id'], 'att_upload_operation_receipt');
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE att_uploads ADD CONSTRAINT att_upload_operation_custody_rollback_safe CHECK (operation_id IS NULL)');
            Schema::table((new UploadIntent)->getTable(), function (Blueprint $table): void {
                $table->dropUnique('att_upload_operation_receipt');
                $table->dropColumn('operation_id');
            });
        });
    }
};
