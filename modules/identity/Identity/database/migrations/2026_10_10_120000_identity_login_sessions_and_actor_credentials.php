<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audience-scoped login sessions and opaque actor credentials.
 * The credential is stored only as a sha256 hash. No cross-service FK.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('blocked_at')->nullable();
            $table->unsignedInteger('principal_revision')->default(1);
        });

        Schema::create('idt_login_sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->uuid('account_id')->index();
            $table->string('audience', 64);
            $table->unsignedInteger('revision')->default(1);
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->index(['account_id', 'audience']);
        });

        Schema::create('idt_actor_credentials', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('credential_hash', 64)->unique();
            $table->string('audience', 64);
            $table->uuid('account_id')->index();
            $table->string('session_id');
            $table->unsignedInteger('session_revision');
            $table->unsignedInteger('principal_revision');
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at');
            $table->index(['account_id', 'audience']);
            $table->foreign('account_id')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::table('idt_login_sessions', function (Blueprint $table): void {
            $table->foreign('account_id')->references('id')->on('users')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER idt_login_sessions_canonical_reference
                BEFORE INSERT OR UPDATE ON idt_login_sessions
                FOR EACH ROW EXECUTE FUNCTION idt_guard_canonical_reference('account_id');
            CREATE TRIGGER idt_actor_credentials_canonical_reference
                BEFORE INSERT OR UPDATE ON idt_actor_credentials
                FOR EACH ROW EXECUTE FUNCTION idt_guard_canonical_reference('account_id');
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_actor_credentials');
        Schema::dropIfExists('idt_login_sessions');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['blocked_at', 'principal_revision']);
        });
    }
};
