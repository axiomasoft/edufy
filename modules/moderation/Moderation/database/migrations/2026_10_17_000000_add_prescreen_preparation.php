<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Moderation\Domain\Models\PrescreenVerdict;
use Moderation\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        Schema::table((new PrescreenVerdict)->getTable(), function (Blueprint $table): void {
            // Existing verdicts keep their original committed identity. New requests
            // bind all moderation inputs and retain their prepared result for retry.
            $table->string('preparation', 12)->default('committed');
            $table->char('request_binding', 64)->nullable();
            $table->jsonb('prepared_outcome')->nullable();
            $table->unique(['owner', 'object_type', 'object_id', 'object_revision', 'policy_version'], 'mod_prescreen_revision_key');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        // Validated under the DDL lock, across all tenants. Losing a dispatched or
        // completed intent would allow a later retry to repeat remote mutations.
        DB::statement('ALTER TABLE '.(new PrescreenVerdict)->getTable().' ADD CONSTRAINT mod_prescreen_custody_rollback_safe CHECK (request_binding IS NULL)');
        Schema::table((new PrescreenVerdict)->getTable(), function (Blueprint $table): void {
            $table->dropUnique('mod_prescreen_revision_key');
            $table->dropColumn(['preparation', 'request_binding', 'prepared_outcome']);
        });
    }
};
