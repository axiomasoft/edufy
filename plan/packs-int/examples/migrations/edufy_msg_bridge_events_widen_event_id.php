<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Messenger\Infrastructure\Composition\OwnerAdmission;

/**
 * Эталон миграции P8.3 (modules/community/Messenger/database/migrations/).
 *
 * Расширяет `msg_bridge_events.event_id` с `CHAR(26)` (исторический ULID) до `VARCHAR(64)`,
 * чтобы принимать 36-символьные UUIDv7 события из SocKit OutboxRelay (`posts.published`),
 * сохраняя при этом обратную совместимость с историческими 26-символьными ULID-записями.
 *
 * Исправления по Audit A & Audit B (#42):
 * - Импортируется реальный `Messenger\Infrastructure\Composition\OwnerAdmission`
 *   (несуществующий `Edufy\Kernel\Admission\OwnerAdmission` удалён).
 * - `down()` безопасно выполняется в чистой одноразовой БД (гейт C10 `migrate:reset`) и
 *   явно блокирует разрушительное сужение `CHAR(26)`, если в таблице есть UUIDv7-строки длиной > 26 байт.
 */
return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('community.migrations.execute');

        DB::statement('ALTER TABLE msg_bridge_events ALTER COLUMN event_id TYPE VARCHAR(64) USING btrim(event_id)');
        DB::statement('ALTER TABLE msg_bridge_events DROP CONSTRAINT IF EXISTS msg_bridge_events_event_id_nonempty_chk');
        DB::statement('
            ALTER TABLE msg_bridge_events
                ADD CONSTRAINT msg_bridge_events_event_id_nonempty_chk
                    CHECK (length(btrim(event_id)) BETWEEN 26 AND 64)
        ');
    }

    public function down(): void
    {
        OwnerAdmission::require('community.migrations.execute');

        DB::statement('ALTER TABLE msg_bridge_events DROP CONSTRAINT IF EXISTS msg_bridge_events_event_id_nonempty_chk');

        // Безопасный откат: в чистом C10 migrate:reset таблица пуста (0 строк > 26 байт),
        // поэтому сужение проходит без ошибок. В непустой БД с UUIDv7-записями (36 байт)
        // откат явно отказывает с диагностическим исключением, предотвращая усечение PK.
        DB::statement(<<<'SQL'
            DO $$
            DECLARE
                v_overflow_count bigint;
            BEGIN
                SELECT count(*) INTO v_overflow_count
                FROM msg_bridge_events
                WHERE length(btrim(event_id)) > 26;

                IF v_overflow_count > 0 THEN
                    RAISE EXCEPTION 'Cannot narrow msg_bridge_events.event_id to CHAR(26): % rows contain UUID/wide event_id (> 26 bytes). Archive or migrate rows before rollback.', v_overflow_count
                        USING ERRCODE = '22001';
                END IF;
            END
            $$;
        SQL);

        DB::statement('ALTER TABLE msg_bridge_events ALTER COLUMN event_id TYPE CHAR(26) USING rpad(btrim(event_id), 26, \' \')');
    }
};
