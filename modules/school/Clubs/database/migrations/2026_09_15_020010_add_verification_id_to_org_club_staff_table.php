<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('org_club_staff', function (Blueprint $table): void {
            $table->uuid('verification_id')->nullable();
            $table->foreign(['verification_id', 'id'], 'org_club_staff_own_verification_fk')
                ->references(['id', 'club_staff_id'])->on('org_club_staff_verifications')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('org_club_staff', function (Blueprint $table): void {
            $table->dropForeign('org_club_staff_own_verification_fk');
            $table->dropColumn('verification_id');
        });
    }
};
