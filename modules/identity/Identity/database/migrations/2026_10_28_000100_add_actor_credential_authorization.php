<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('idt_actor_credentials', function (Blueprint $table): void {
            // Null means legacy, unscoped authority; never infer a school from the caller.
            $table->jsonb('authorization')->nullable();
            // A missing retained source must deny validation, including after erasure.
            $table->uuid('source_credential_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('idt_actor_credentials', function (Blueprint $table): void {
            $table->dropColumn(['authorization', 'source_credential_id']);
        });
    }
};
