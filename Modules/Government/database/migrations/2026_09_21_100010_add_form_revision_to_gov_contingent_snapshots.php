<?php

declare(strict_types=1);

use Government\Domain\Models\GovSchoolContingentSnapshot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new GovSchoolContingentSnapshot)->getTable(), function (Blueprint $table): void {
            $table->string('form_regulation_ref', 40)->default('483/2025-09-16')->after('academic_year_id');
            $table->char('form_okud', 7)->default('0609562')->after('form_regulation_ref');
            $table->string('reporting_year_label', 9)->default('2025/2026')->after('form_okud');
            $table->string('payload_schema_version', 20)->nullable()->after('payload');
            $table->boolean('is_backfill')->default(false)->after('submitted_at');
        });

        DB::statement("ALTER TABLE gov_school_contingent_snapshots ADD CONSTRAINT gov_contingent_form_okud_domain CHECK (form_okud = '0609562')");
        DB::statement("ALTER TABLE gov_school_contingent_snapshots ADD CONSTRAINT gov_contingent_form_regulation_domain CHECK (form_regulation_ref IN ('483/2025-09-16','358/2024-08-12'))");
        DB::statement("ALTER TABLE gov_school_contingent_snapshots ADD CONSTRAINT gov_contingent_reporting_year_label_domain CHECK (reporting_year_label ~ '^[0-9]{4}/[0-9]{4}$')");
        DB::statement('ALTER TABLE gov_school_contingent_snapshots ADD CONSTRAINT gov_contingent_payload_schema_pair CHECK ((payload IS NULL) = (payload_schema_version IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE gov_school_contingent_snapshots DROP CONSTRAINT IF EXISTS gov_contingent_payload_schema_pair');
        DB::statement('ALTER TABLE gov_school_contingent_snapshots DROP CONSTRAINT IF EXISTS gov_contingent_reporting_year_label_domain');
        DB::statement('ALTER TABLE gov_school_contingent_snapshots DROP CONSTRAINT IF EXISTS gov_contingent_form_regulation_domain');
        DB::statement('ALTER TABLE gov_school_contingent_snapshots DROP CONSTRAINT IF EXISTS gov_contingent_form_okud_domain');

        Schema::table((new GovSchoolContingentSnapshot)->getTable(), function (Blueprint $table): void {
            $table->dropColumn([
                'form_regulation_ref',
                'form_okud',
                'reporting_year_label',
                'payload_schema_version',
                'is_backfill',
            ]);
        });
    }
};
