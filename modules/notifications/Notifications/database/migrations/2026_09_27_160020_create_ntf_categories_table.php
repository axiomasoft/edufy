<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Notifications\Domain\Models\NotificationCategoryRecord;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Infrastructure\Composition\NotificationsAdmission;

return new class extends Migration
{
    public function up(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        $categories = (new NotificationCategoryRecord)->getTable();
        $preferences = (new NotificationPreference)->getTable();
        Schema::create($categories, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('key', 30)->unique();
            $table->string('owner_module', 20)->index('ntf_categories_owner_idx');
            $table->boolean('is_crisis_floor')->default(false);
            $table->boolean('default_enabled')->default(true);
            $table->jsonb('allowed_channels');
            $table->text('description');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE {$categories} ADD CONSTRAINT ntf_categories_floor_valid CHECK (NOT is_crisis_floor OR (is_active AND default_enabled AND allowed_channels @> '[\"inapp\"]'::jsonb))");
        // A3.1 (ADR-006): categories declared by other services' modules reach ntf_categories through the
        // notifications category protocol (pending:B5.1), not by reading the platform module catalog from a migration.
        Schema::table($preferences, function (Blueprint $table) use ($categories): void {
            $table->foreign('category', 'ntf_preferences_category_fk')->references('key')->on($categories)->restrictOnDelete();
        });
        DB::statement(<<<SQL
CREATE OR REPLACE FUNCTION ntf_guard_category_floor() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.channel = 'inapp' AND NOT NEW.is_enabled AND EXISTS (
        SELECT 1 FROM {$categories} WHERE key = NEW.category AND is_crisis_floor
    ) THEN
        RAISE EXCEPTION 'Mandatory category in-app preference cannot be disabled' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
SQL);
        DB::statement(<<<SQL
CREATE TRIGGER ntf_preferences_category_floor BEFORE INSERT OR UPDATE ON {$preferences}
FOR EACH ROW EXECUTE FUNCTION ntf_guard_category_floor();
SQL);
        DB::statement(<<<SQL
CREATE OR REPLACE FUNCTION ntf_guard_registry_floor() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.is_crisis_floor AND NOT NEW.is_crisis_floor THEN
        RAISE EXCEPTION 'Mandatory category floor cannot be weakened' USING ERRCODE = '23514';
    END IF;
    IF NEW.is_crisis_floor AND EXISTS (
        SELECT 1 FROM {$preferences} WHERE category = NEW.key AND channel = 'inapp' AND NOT is_enabled
    ) THEN
        RAISE EXCEPTION 'Existing preferences violate mandatory category floor' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
SQL);
        DB::statement(<<<SQL
CREATE TRIGGER ntf_categories_preserve_floor BEFORE UPDATE ON {$categories}
FOR EACH ROW EXECUTE FUNCTION ntf_guard_registry_floor();
SQL);
    }

    public function down(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        $preferences = (new NotificationPreference)->getTable();
        DB::statement("DROP TRIGGER ntf_preferences_category_floor ON {$preferences}");
        DB::statement('DROP FUNCTION ntf_guard_category_floor()');
        DB::statement('DROP FUNCTION ntf_guard_registry_floor() CASCADE');
        Schema::table($preferences, function (Blueprint $table): void {
            $table->dropForeign('ntf_preferences_category_fk');
        });
        Schema::dropIfExists((new NotificationCategoryRecord)->getTable());
    }
};
