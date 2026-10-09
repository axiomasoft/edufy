<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Platform\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    /**
     * A3.1 (ADR-006): platform rows keep identity user IDs and school IDs as owner IDs; the former foreign keys to
     * identity.users / school.org_schools are cross-service and are not created. Kept as a no-op so installations
     * that already ran it keep a consistent migrations table; ON DELETE SET NULL semantics move to owner events (B/C).
     */
    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
    }

    public function down(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        foreach (['domain_event_outbox' => ['domain_event_outbox_school_id_fk', 'domain_event_outbox_actor_id_fk'],
            'audit_log' => ['audit_log_school_id_fk', 'audit_log_actor_id_fk'], 'set_values' => ['set_values_updated_by_fk']] as $table => $constraints) {
            foreach ($constraints as $constraint) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$constraint}");
            }
        }
    }
};
