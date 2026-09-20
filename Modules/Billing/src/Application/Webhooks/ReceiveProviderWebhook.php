<?php

declare(strict_types=1);

namespace Billing\Application\Webhooks;

use Billing\Domain\Enums\WebhookStatus;
use Billing\Domain\Models\PaymentWebhook;
use Billing\Infrastructure\Payments\PaymentProviderManager;
use Illuminate\Support\Str;
use LogicException;
use Platform\Contracts\TenantContext;

final readonly class ReceiveProviderWebhook
{
    public function __construct(
        private PaymentProviderManager $providers,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, mixed>  $headers
     * @param  array<string, mixed>  $payload
     * @return array{duplicate: bool, webhook_id: ?string}
     */
    public function execute(string $provider, array $headers, array $payload): array
    {
        if (! $this->providers->acceptsWebhooks()) {
            throw new LogicException('Payment provider driver is not configured.');
        }

        /** @var array{duplicate: bool, webhook_id: ?string} $result */
        $result = $this->tenant->runPlatform(function () use ($provider, $headers, $payload): array {
            $verified = $this->providers->verifyWebhook(provider: $provider, headers: $headers, payload: $payload);

            $webhookId = (string) Str::uuid7();

            $inserted = PaymentWebhook::query()->insertOrIgnore([
                'id' => $webhookId,
                'provider' => $provider,
                'external_event_id' => $verified['external_event_id'],
                'payload' => json_encode($verified['payload'], JSON_THROW_ON_ERROR),
                'status' => WebhookStatus::Received->value,
            ]);

            if ($inserted === 1) {
                return [
                    'duplicate' => false,
                    'webhook_id' => $webhookId,
                ];
            }

            $existingId = PaymentWebhook::query()
                ->where('provider', $provider)
                ->where('external_event_id', $verified['external_event_id'])
                ->value('id');

            return [
                'duplicate' => true,
                'webhook_id' => is_string($existingId) ? $existingId : null,
            ];
        });

        return $result;
    }
}
