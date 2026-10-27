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
        Schema::create('idt_sanction_projection_source', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->uuid('epoch')->nullable();
        });
        DB::table('idt_sanction_projection_source')->insert(['id' => 1, 'epoch' => null]);
        Schema::create('idt_sanction_projection_runs', function (Blueprint $table): void {
            $table->string('id', 36)->primary(); // "platform" or the exact authorized school UUID
            $table->uuid('school_id')->nullable()->unique();
            $table->string('phase', 16);
            $table->uuid('attempt_id');
            $table->uuid('snapshot_id')->nullable();
            $table->uuid('source_epoch')->nullable();
            $table->decimal('snapshot_watermark', 20, 0)->nullable();
            $table->decimal('target_watermark', 20, 0)->nullable();
            $table->decimal('position', 20, 0)->nullable();
            $table->uuid('last_sanction_id')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->text('continuation')->nullable();
            $table->text('cursor')->nullable();
            $table->unsignedInteger('pages')->default(0);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE idt_sanction_projection_runs ADD CHECK (phase IN ('snapshot', 'replay', 'complete', 'invalid'))");
        DB::statement("ALTER TABLE idt_sanction_projection_runs ADD CHECK ((id = 'platform' AND school_id IS NULL) OR (school_id IS NOT NULL AND id = school_id::text))");
        Schema::create('idt_sanction_projection_records', function (Blueprint $table): void {
            $table->uuid('id')->primary(); // every overlapping owner sanction ID, including tombstones
            $table->uuid('school_id')->nullable()->index();
            $table->uuid('snapshot_id');
            $table->uuid('user_id')->index();
            $table->string('kind', 32);
            $table->string('sanction_status', 16);
            $table->bigInteger('sanction_revision');
            $table->boolean('deleted');
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE idt_sanction_projection_records ADD CHECK (sanction_revision >= 1 AND sanction_status IN ('active', 'revoked', 'expired'))");
        DB::statement("ALTER TABLE idt_sanction_projection_records ADD CHECK ((kind = 'platform_ban' AND school_id IS NULL) OR (kind = 'teaching_suspension' AND school_id IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_sanction_projection_records');
        Schema::dropIfExists('idt_sanction_projection_runs');
        Schema::dropIfExists('idt_sanction_projection_source');
    }
};
