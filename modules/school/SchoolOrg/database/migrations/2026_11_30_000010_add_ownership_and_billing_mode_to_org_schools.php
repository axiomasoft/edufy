<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('school.migrations.execute');

        Schema::table('org_schools', function (Blueprint $table): void {
            $table->string('billing_classification_status', 24)->default('pending_classification');
            $table->timestampTz('billing_profile_classified_at')->nullable();
            $table->string('ownership_kind', 32)->nullable();
            $table->string('billing_mode', 32)->nullable();
            $table->unsignedBigInteger('billing_profile_revision')->default(1);
        });

        DB::statement("
            ALTER TABLE org_schools
                ADD CONSTRAINT org_schools_billing_classification_status_chk
                    CHECK (billing_classification_status IN ('pending_classification', 'classified')),
                ADD CONSTRAINT org_schools_ownership_kind_chk
                    CHECK (ownership_kind IS NULL OR ownership_kind IN (
                        'public_municipal', 'public_regional', 'public_federal', 'autonomous', 'private'
                    )),
                ADD CONSTRAINT org_schools_billing_mode_chk
                    CHECK (billing_mode IS NULL OR billing_mode IN (
                        'ministry_delegated', 'delegated_plus_topup', 'self_pay'
                    )),
                ADD CONSTRAINT org_schools_billing_profile_revision_chk
                    CHECK (billing_profile_revision >= 1),
                ADD CONSTRAINT org_schools_ownership_billing_consistency
                    CHECK (
                        (
                            billing_classification_status = 'pending_classification'
                            AND billing_profile_classified_at IS NULL
                            AND ownership_kind IS NULL
                            AND billing_mode IS NULL
                        )
                        OR (
                            billing_classification_status = 'classified'
                            AND billing_profile_classified_at IS NOT NULL
                            AND ownership_kind IS NOT NULL
                            AND billing_mode IS NOT NULL
                            AND (ownership_kind <> 'private' OR billing_mode = 'self_pay')
                            AND (
                                ownership_kind NOT IN ('public_municipal', 'public_regional', 'public_federal')
                                OR billing_mode <> 'self_pay'
                            )
                        )
                    )
        ");

        DB::statement('
            CREATE INDEX org_schools_ownership_billing_idx
                ON org_schools (billing_classification_status, ownership_kind, billing_mode)
                WHERE is_active = true
        ');
    }

    public function down(): void
    {
        OwnerAdmission::require('school.migrations.execute');

        DB::statement('DROP INDEX IF EXISTS org_schools_ownership_billing_idx');
        DB::statement('
            ALTER TABLE org_schools
                DROP CONSTRAINT IF EXISTS org_schools_ownership_billing_consistency,
                DROP CONSTRAINT IF EXISTS org_schools_billing_profile_revision_chk,
                DROP CONSTRAINT IF EXISTS org_schools_billing_mode_chk,
                DROP CONSTRAINT IF EXISTS org_schools_ownership_kind_chk,
                DROP CONSTRAINT IF EXISTS org_schools_billing_classification_status_chk
        ');

        Schema::table('org_schools', function (Blueprint $table): void {
            $table->dropColumn([
                'billing_classification_status',
                'billing_profile_classified_at',
                'ownership_kind',
                'billing_mode',
                'billing_profile_revision',
            ]);
        });
    }
};
