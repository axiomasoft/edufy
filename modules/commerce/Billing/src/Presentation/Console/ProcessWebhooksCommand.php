<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Webhooks\ProcessWebhookEvent;
use Billing\Domain\Enums\WebhookStatus;
use Billing\Domain\Models\PaymentWebhook;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

final class ProcessWebhooksCommand extends Command
{
    protected $signature = 'billing:webhooks:process {--limit=100}';

    protected $description = 'Process received and retryable payment webhooks from inbox';

    public function handle(ProcessWebhookEvent|false|null $processor = null, TenantContext|false|null $tenant = null): int
    {
        OwnerAdmission::require('commerce.console.processwebhookscommand');
        $processor = OwnerAdmission::resolve($processor, ProcessWebhookEvent::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
        $limit = max(1, (int) $this->option('limit'));
        $processed = 0;
        $failed = 0;

        $tenant->runFor(TenantKey::platform(), function () use ($processor, $limit, &$processed, &$failed): void {
            PaymentWebhook::query()
                ->whereIn('status', [
                    WebhookStatus::Received->value,
                    WebhookStatus::Retryable->value,
                ])
                ->where(function (Builder $query): void {
                    $query->whereNull('next_retry_at')
                        ->orWhere('next_retry_at', '<=', now());
                })
                ->orderBy('received_at')
                ->limit($limit)
                ->pluck('id')
                ->each(function (mixed $webhookId) use ($processor, &$processed, &$failed): void {
                    if (! is_string($webhookId)) {
                        return;
                    }

                    try {
                        $processor->execute(webhookId: $webhookId);
                        $processed++;
                    } catch (Throwable $exception) {
                        $failed++;
                        $this->error("Webhook [{$webhookId}] failed: {$exception->getMessage()}");
                    }
                });
        });

        $this->info("Processed {$processed} webhook(s); {$failed} recorded for retry or terminal failure.");

        return self::SUCCESS;
    }
}
