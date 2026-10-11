<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Infrastructure\Composition\NotificationsAdmission;

return new class extends Migration
{
    public function up(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        Schema::table('notification_delivery_intents', function (Blueprint $table): void {
            $table->uuid('notification_id')->nullable()->change();
            $table->timestampTz('notification_created_at')->nullable()->change();
            $table->string('kind', 10)->default('digest');
            $table->string('category', 20)->nullable();
            $table->jsonb('payload')->default('{}');
            $table->string('dedup_key', 64)->nullable();
            $table->dropUnique('ntf_delivery_intents_window_channel_unique');
            $table->index(['status', 'claimed_at', 'id'], 'ntf_delivery_intents_stale_idx');
        });
        // Исторические строки сохраняются; intent без payload продолжает ссылаться на свою партицию.
        $this->forEachOwnContext(operation: function (): void {
            NotificationDeliveryIntent::query()->orderBy('id')->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    $kind = $row->parent_visibility === null ? 'digest' : 'parent';
                    $key = $kind === 'digest'
                        ? implode(':', ['digest', $row->recipient_id, $row->school_id ?? 'platform', $row->window_starts_at->getTimestamp(), $row->window_ends_at->getTimestamp(), $row->channel->value])
                        : 'legacy-parent:'.$row->id;
                    if ($kind === 'parent') {
                        $source = Notification::query()->where('id', $row->notification_id)->where('created_at', $row->notification_created_at)->first();
                        $eventId = $source?->data['event_id'] ?? null;
                        if (is_string($eventId) && $eventId !== '') {
                            $key = implode(':', ['parent', $row->recipient_id, $row->school_id, $eventId, $row->parent_visibility, $row->visibility_entity_id, $row->channel->value]);
                        }
                    }
                    if ($kind === 'parent' && NotificationDeliveryIntent::query()->where('dedup_key', hash('sha256', $key))->exists()) {
                        // Старые повторные строки сохраняются, но незавершённый дубль больше не отправляется.
                        $key = 'legacy-parent:'.$row->id;
                        if (in_array($row->status, ['pending', 'delivering'], true)) {
                            $row->update(['status' => 'abandoned', 'claim_token' => null, 'claimed_at' => null]);
                        }
                    }
                    $row->update(['kind' => $kind, 'dedup_key' => hash('sha256', $key)]);
                }
            });
        });
        Schema::table('notification_delivery_intents', function (Blueprint $table): void {
            $table->string('dedup_key', 64)->nullable(false)->change();
            $table->unique('dedup_key', 'ntf_delivery_intents_dedup_unique');
        });
    }

    public function down(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');
        // При наличии новых parent intents rollback не должен уничтожать историю или вводить конфликтующий старый unique.
        $this->forEachOwnContext(operation: function (): void {
            if (NotificationDeliveryIntent::query()->whereNull('notification_id')->exists()) {
                throw new LogicException('Rollback требует отсутствия незавершённых parent intents; история сохранена.');
            }
            if (NotificationDeliveryIntent::query()->select('recipient_id')->groupBy('recipient_id', 'school_key', 'window_starts_at', 'window_ends_at', 'channel')->havingRaw('count(*) > 1')->exists()) {
                throw new LogicException('Rollback не может восстановить старый unique; история сохранена.');
            }
        });
        Schema::table('notification_delivery_intents', function (Blueprint $table): void {
            $table->dropUnique('ntf_delivery_intents_dedup_unique');
            $table->dropIndex('ntf_delivery_intents_stale_idx');
            $table->dropColumn(['kind', 'category', 'payload', 'dedup_key']);
            $table->uuid('notification_id')->nullable(false)->change();
            $table->timestampTz('notification_created_at')->nullable(false)->change();
            $table->unique(['recipient_id', 'school_key', 'window_starts_at', 'window_ends_at', 'channel'], 'ntf_delivery_intents_window_channel_unique');
        });
    }

    /**
     * A3.1 (ADR-006): platform context plus the context of every school present in this owner's own rows — replaces
     * the platform DataLifecycleRegistry::forEachContext call (a migration reads only its own schema).
     */
    private function forEachOwnContext(callable $operation): void
    {
        $tenant = app(TenantContext::class);
        $tenant->runFor(TenantKey::platform(), operation: $operation);
        foreach (DB::table('notification_delivery_intents')->whereNotNull('school_id')->distinct()->orderBy('school_id')->pluck('school_id') as $schoolId) {
            $tenant->runFor(new TenantKey('school', (string) $schoolId), $operation);
        }
    }
};
