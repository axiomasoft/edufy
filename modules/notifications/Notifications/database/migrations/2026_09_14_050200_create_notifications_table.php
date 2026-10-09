<?php

declare(strict_types=1);

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Notifications\Domain\Models\Notification;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        $table = (new Notification)->getTable();
        $schools = (new School)->getTable();

        DB::statement(<<<SQL
            CREATE TABLE {$table} (
                id uuid NOT NULL,
                type varchar(255) NOT NULL,
                notifiable_type varchar(255) NOT NULL,
                notifiable_id uuid NOT NULL,
                data jsonb NOT NULL,
                read_at timestamptz NULL,
                delivered_in_digest boolean NOT NULL DEFAULT false,
                category varchar(30) NOT NULL,
                school_id uuid NULL REFERENCES {$schools}(id) ON DELETE RESTRICT,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        $start = new DateTimeImmutable('first day of this month midnight', new DateTimeZone('UTC'));
        $end = $start->modify('+1 month');
        $partition = sprintf('notifications_y%s_m%s', $start->format('Y'), $start->format('m'));

        DB::statement(sprintf(
            "CREATE TABLE %s PARTITION OF %s FOR VALUES FROM ('%s') TO ('%s')",
            $partition,
            $table,
            $start->format('Y-m-d H:i:sP'),
            $end->format('Y-m-d H:i:sP'),
        ));
        DB::statement("CREATE INDEX notifications_notifiable_morph_idx ON {$table} (notifiable_type, notifiable_id)");
        DB::statement("CREATE INDEX notifications_unread_digest_idx ON {$table} (notifiable_id, created_at) WHERE read_at IS NULL AND delivered_in_digest = false");
        DB::statement("CREATE INDEX notifications_school_created_idx ON {$table} (school_id, created_at)");
    }

    public function down(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        Schema::dropIfExists((new Notification)->getTable());
    }
};
