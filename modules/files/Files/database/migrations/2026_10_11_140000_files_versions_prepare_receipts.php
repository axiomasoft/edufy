<?php

declare(strict_types=1);

use Files\Domain\Models\DownloadReceipt;
use Files\Domain\Models\File;
use Files\Domain\Models\PreparedAttachment;
use Files\Domain\Models\PreparedAttachmentFile;
use Files\Domain\Models\ScanVerdict;
use Files\Domain\Models\UploadIntent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B3.1 upload intent, immutable version columns, scan verdicts, prepare set, download receipts.
 * Account columns reuse k1_guard_canonical_reference. No new SQL capability.
 */
return new class extends Migration
{
    public function up(): void
    {
        $files = (new File)->getTable();

        Schema::table($files, function (Blueprint $table): void {
            $table->char('sha256', 64)->nullable();
            $table->unsignedInteger('version_number')->default(1);
            $table->unsignedInteger('scan_revision')->default(0);
            $table->string('owner_service', 40)->nullable();
            $table->string('owner_purpose', 80)->nullable();
            $table->unsignedInteger('expected_object_revision')->nullable();
        });
        DB::statement("ALTER TABLE {$files} ALTER COLUMN uploaded_by DROP NOT NULL");
        DB::statement("ALTER TABLE {$files} ADD CONSTRAINT att_files_sha256_hex CHECK (sha256 IS NULL OR sha256 ~ '^[0-9a-f]{64}$')");
        DB::statement("ALTER TABLE {$files} ADD CONSTRAINT att_files_version_number_pos CHECK (version_number >= 1)");
        DB::unprepared(<<<SQL
CREATE OR REPLACE FUNCTION att_files_immutable_bytes() RETURNS trigger
LANGUAGE plpgsql
AS \$body\$
BEGIN
    IF OLD.sha256 IS NOT NULL AND (
        NEW.sha256 IS DISTINCT FROM OLD.sha256
        OR NEW.size_bytes IS DISTINCT FROM OLD.size_bytes
        OR NEW.storage_key IS DISTINCT FROM OLD.storage_key
        OR NEW.disk IS DISTINCT FROM OLD.disk
        OR NEW.version_number IS DISTINCT FROM OLD.version_number
    ) THEN
        RAISE EXCEPTION 'immutable file bytes';
    END IF;
    RETURN NEW;
END;
\$body\$;
CREATE TRIGGER att_files_immutable_bytes BEFORE UPDATE ON {$files}
    FOR EACH ROW EXECUTE FUNCTION att_files_immutable_bytes();
SQL);

        Schema::create((new UploadIntent)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('caller_service', 40);
            $table->string('purpose');
            $table->string('content_type');
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('scope_type', 40);
            $table->string('scope_id', 64)->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();
            $table->index('expires_at');
        });

        Schema::create((new ScanVerdict)->getTable(), function (Blueprint $table) use ($files): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('file_version_id')->constrained($files)->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->string('verdict', 16);
            $table->timestampTz('created_at');
            $table->unique(['file_version_id', 'revision']);
        });
        DB::statement("ALTER TABLE att_scan_verdicts ADD CONSTRAINT att_scan_verdicts_domain CHECK (verdict IN ('clean', 'infected', 'skipped'))");

        Schema::create((new PreparedAttachment)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('operation_id')->unique();
            $table->string('caller_service', 40);
            $table->string('object_type');
            $table->uuid('object_id');
            $table->uuid('actor_account_id');
            $table->string('purpose', 80);
            $table->unsignedInteger('expected_object_revision')->nullable();
            $table->string('scope_type', 40);
            $table->string('scope_id', 64)->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();
            $table->index('expires_at');
        });
        DB::unprepared(<<<'SQL'
CREATE TRIGGER k1_canonical_reference_prepared BEFORE INSERT OR UPDATE ON att_prepared_attachments
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('actor_account_id');
SQL);

        Schema::create((new PreparedAttachmentFile)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('prepared_id')->constrained('att_prepared_attachments')->cascadeOnDelete();
            $table->uuid('file_version_id');
            $table->unsignedInteger('expected_version_number');
            $table->unsignedInteger('expected_scan_revision');
            $table->unsignedSmallInteger('position');
            $table->unique(['prepared_id', 'file_version_id']);
            $table->index('file_version_id');
        });

        Schema::create((new DownloadReceipt)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('file_version_id');
            $table->string('caller_service', 40);
            $table->string('owner_service', 40);
            $table->uuid('actor_account_id');
            $table->unsignedInteger('scan_revision');
            $table->char('sha256', 64);
            $table->string('object_type');
            $table->uuid('object_id');
            $table->unsignedInteger('expected_object_revision')->nullable();
            $table->string('scope_type', 40);
            $table->string('scope_id', 64)->nullable();
            $table->string('purpose', 80);
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->index('file_version_id');
            $table->index('expires_at');
        });
        DB::unprepared(<<<'SQL'
CREATE TRIGGER k1_canonical_reference_receipt BEFORE INSERT OR UPDATE ON att_download_receipts
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('actor_account_id');
SQL);
    }

    public function down(): void
    {
        $files = (new File)->getTable();

        DB::unprepared(<<<SQL
DROP TRIGGER IF EXISTS k1_canonical_reference_receipt ON att_download_receipts;
DROP TRIGGER IF EXISTS k1_canonical_reference_prepared ON att_prepared_attachments;
DROP TRIGGER IF EXISTS att_files_immutable_bytes ON {$files};
DROP FUNCTION IF EXISTS att_files_immutable_bytes();
SQL);
        Schema::dropIfExists((new DownloadReceipt)->getTable());
        Schema::dropIfExists((new PreparedAttachmentFile)->getTable());
        Schema::dropIfExists((new PreparedAttachment)->getTable());
        Schema::dropIfExists((new ScanVerdict)->getTable());
        Schema::dropIfExists((new UploadIntent)->getTable());

        DB::statement("ALTER TABLE {$files} DROP CONSTRAINT IF EXISTS att_files_sha256_hex");
        DB::statement("ALTER TABLE {$files} DROP CONSTRAINT IF EXISTS att_files_version_number_pos");
        DB::statement("DELETE FROM {$files} WHERE uploaded_by IS NULL");
        DB::statement("ALTER TABLE {$files} ALTER COLUMN uploaded_by SET NOT NULL");
        Schema::table($files, function (Blueprint $table): void {
            $table->dropColumn([
                'sha256',
                'version_number',
                'scan_revision',
                'owner_service',
                'owner_purpose',
                'expected_object_revision',
            ]);
        });
    }
};
