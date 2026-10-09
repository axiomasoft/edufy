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
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->timestampTz('next_retry_at')->nullable();
            $table->text('last_error')->nullable();
        });

        DB::statement("CREATE INDEX bil_payment_webhooks_retry_idx ON {$this->table()} (status, next_retry_at, received_at)");

        $this->replaceStatusDomain(statuses: $this->enumValues(WebhookStatus::cases()));
    }

    public function down(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        DB::table($this->table())->where('status', WebhookStatus::Retryable->value)->update([
            'status' => WebhookStatus::Failed->value,
        ]);

        $this->replaceStatusDomain(statuses: $this->enumValues([
            WebhookStatus::Received,
            WebhookStatus::Processed,
            WebhookStatus::Failed,
        ]));

        DB::statement('DROP INDEX IF EXISTS bil_payment_webhooks_retry_idx');

        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn(['attempt_count', 'next_retry_at', 'last_error']);
        });
    }

    private function table(): string
    {
        return (new PaymentWebhook)->getTable();
    }

    private function replaceStatusDomain(string $statuses): void
    {
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT IF EXISTS bil_payment_webhooks_status_domain");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_payment_webhooks_status_domain CHECK (status IN ({$statuses}))");
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
