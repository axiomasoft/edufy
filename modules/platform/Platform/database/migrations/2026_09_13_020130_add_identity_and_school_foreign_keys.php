<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        DB::statement('ALTER TABLE set_values ADD CONSTRAINT set_values_updated_by_fk FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL');
        DB::statement('ALTER TABLE audit_log ADD CONSTRAINT audit_log_actor_id_fk FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL');
        DB::statement('ALTER TABLE audit_log ADD CONSTRAINT audit_log_school_id_fk FOREIGN KEY (school_id) REFERENCES org_schools (id) ON DELETE SET NULL');
        DB::statement('ALTER TABLE domain_event_outbox ADD CONSTRAINT domain_event_outbox_actor_id_fk FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL');
        DB::statement('ALTER TABLE domain_event_outbox ADD CONSTRAINT domain_event_outbox_school_id_fk FOREIGN KEY (school_id) REFERENCES org_schools (id) ON DELETE SET NULL');
    }

    public function down(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        DB::statement('ALTER TABLE domain_event_outbox DROP CONSTRAINT domain_event_outbox_school_id_fk');
        DB::statement('ALTER TABLE domain_event_outbox DROP CONSTRAINT domain_event_outbox_actor_id_fk');
        DB::statement('ALTER TABLE audit_log DROP CONSTRAINT audit_log_school_id_fk');
        DB::statement('ALTER TABLE audit_log DROP CONSTRAINT audit_log_actor_id_fk');
        DB::statement('ALTER TABLE set_values DROP CONSTRAINT set_values_updated_by_fk');
    }
};
