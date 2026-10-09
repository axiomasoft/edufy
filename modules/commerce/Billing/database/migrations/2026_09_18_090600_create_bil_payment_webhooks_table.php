<?php

declare(strict_types=1);

use Billing\Domain\Enums\WebhookStatus;
use Billing\Domain\Models\PaymentWebhook;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider', 30);
            $table->string('external_event_id', 120);
            $table->jsonb('payload');
            $table->timestampTz('received_at')->useCurrent();
            $table->timestampTz('processed_at')->nullable();
            $table->string('status', 12)->default(WebhookStatus::Received->value);
            $table->unique(['provider', 'external_event_id'], 'bil_payment_webhooks_provider_event_uniq');
            $table->index(['status', 'received_at'], 'bil_payment_webhooks_status_received_idx');
        });

        $statuses = $this->enumValues(WebhookStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_payment_webhooks_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new PaymentWebhook)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
