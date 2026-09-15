<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idt_enrollment_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->string('order_no', 50);
            $table->date('issued_on');
            $table->date('effective_on')->nullable();
            $table->string('order_type', 30);
            $table->string('subject_summary', 200)->nullable();
            $table->foreignUuid('signed_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->string('signer_position', 100)->nullable();
            $table->string('basis_ref', 200)->nullable();
            $table->boolean('is_external')->default(false);
            $table->string('external_issuer', 200)->nullable();
            $table->foreignUuid('file_id')->nullable()->constrained(table: 'att_files')->restrictOnDelete();
            $table->string('signature_ref', 100)->nullable();
            $table->timestampsTz();
            $table->index(['school_id', 'issued_on'], 'idt_enrollment_orders_school_issued_idx');
            $table->index(['school_id', 'order_type', 'issued_on'], 'idt_enrollment_orders_type_idx');
        });

        DB::statement('CREATE UNIQUE INDEX idt_enrollment_orders_no_year_uniq ON idt_enrollment_orders (school_id, order_no, EXTRACT(YEAR FROM issued_on))');
        DB::statement("ALTER TABLE idt_enrollment_orders ADD CONSTRAINT idt_enrollment_orders_type_domain CHECK (order_type IN ('admission','admission_by_transfer','expulsion','expulsion_by_transfer','class_transfer','promotion','retention','gia_admission','graduation','certificate_issue','other')), ADD CONSTRAINT idt_enrollment_orders_external_sync CHECK ((is_external AND signed_by IS NULL AND external_issuer IS NOT NULL) OR (NOT is_external AND signed_by IS NOT NULL AND external_issuer IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_enrollment_orders');
    }
};
