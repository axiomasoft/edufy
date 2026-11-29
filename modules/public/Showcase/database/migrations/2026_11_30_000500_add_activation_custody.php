<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Showcase\Domain\Models\EnrollmentRequest;

return new class extends Migration
{
    public function up(): void
    {
        $table = (new EnrollmentRequest)->getTable(); // pub_enrollment_requests

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->uuid('activation_operation_id')->nullable();
            $blueprint->char('activation_input_digest', 64)->nullable();
            $blueprint->timestampTz('activation_started_at')->nullable();
        });

        DB::statement(<<<SQL
            CREATE UNIQUE INDEX pub_enrollment_requests_activation_op_uniq
                ON {$table} (activation_operation_id)
                WHERE activation_operation_id IS NOT NULL
        SQL);

        DB::statement(<<<SQL
            ALTER TABLE {$table}
                ADD CONSTRAINT pub_enrollment_requests_activation_custody_pair_chk
                CHECK (
                    (activation_operation_id IS NULL AND activation_input_digest IS NULL AND activation_started_at IS NULL)
                    OR (
                        activation_operation_id IS NOT NULL
                        AND activation_input_digest IS NOT NULL
                        AND activation_input_digest ~ '^[0-9a-f]{64}$'
                        AND activation_started_at IS NOT NULL
                    )
                )
        SQL);
    }

    public function down(): void
    {
        $table = (new EnrollmentRequest)->getTable();

        DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS pub_enrollment_requests_activation_custody_pair_chk");
        DB::statement('DROP INDEX IF EXISTS pub_enrollment_requests_activation_op_uniq');

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->dropColumn([
                'activation_operation_id',
                'activation_input_digest',
                'activation_started_at',
            ]);
        });
    }
};
