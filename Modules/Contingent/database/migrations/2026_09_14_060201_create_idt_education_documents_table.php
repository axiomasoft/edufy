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
        Schema::create('idt_education_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('academic_year_id')->constrained(table: 'org_academic_years')->restrictOnDelete();
            $table->string('level', 20);
            $table->string('doc_kind', 20)->default('certificate');
            $table->boolean('with_honors')->default(false);
            $table->string('blank_number', 30);
            $table->unsignedInteger('registry_no');
            $table->date('issued_on');
            $table->foreignUuid('order_id')->nullable()->constrained(table: 'idt_enrollment_orders')->restrictOnDelete();
            $table->foreignUuid('issued_by')->constrained(table: 'users')->restrictOnDelete();
            $table->string('receipt_kind', 20)->nullable();
            $table->date('received_at')->nullable();
            $table->string('postal_ref', 60)->nullable();
            $table->uuid('replaces_document_id')->nullable()->index();
            $table->foreignUuid('file_id')->nullable()->constrained(table: 'att_files')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['school_id', 'level', 'registry_no'], 'idt_education_documents_registry_uniq');
            $table->unique('blank_number', 'idt_education_documents_blank_uniq');
            $table->index(['student_id', 'issued_on'], 'idt_education_documents_student_idx');
        });

        Schema::table('idt_education_documents', function (Blueprint $table): void {
            $table->foreign('replaces_document_id')->references('id')->on('idt_education_documents')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE idt_education_documents ADD CONSTRAINT idt_education_documents_level_domain CHECK (level IN ('basic_general','secondary_general')), ADD CONSTRAINT idt_education_documents_kind_domain CHECK (doc_kind IN ('certificate','duplicate','appendix_duplicate')), ADD CONSTRAINT idt_education_documents_receipt_domain CHECK (receipt_kind IS NULL OR receipt_kind IN ('personally','by_proxy','mail')), ADD CONSTRAINT idt_education_documents_duplicate_link CHECK ((doc_kind = 'certificate') = (replaces_document_id IS NULL)), ADD CONSTRAINT idt_education_documents_mail_ref CHECK (receipt_kind <> 'mail' OR postal_ref IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_education_documents');
    }
};
