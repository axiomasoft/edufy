<?php

declare(strict_types=1);

namespace Billing\Application\Webhooks;

use Billing\Domain\Enums\WebhookStatus;
use Billing\Domain\Models\PaymentWebhook;
use Billing\Infrastructure\Payments\PaymentProviderManager;
use Illuminate\Support\Str;
use LogicException;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ReceiveProviderWebhook
{
    public function __construct(
        private PaymentProviderManager|false|null $providers = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /**
     * @param  array<string, mixed>  $headers
     * @param  array<string, mixed>  $payload
     * @return array{duplicate: bool, webhook_id: ?string}
     */
    public function execute(string $provider, array $headers, array $payload): array
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.billing.receive_webhook');
        if (! \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->providers, \Billing\Infrastructure\Payments\PaymentProviderManager::class)->acceptsWebhooks()) {
            throw new LogicException('Payment provider driver is not configured.');
        }

        /** @var array{duplicate: bool, webhook_id: ?string} $result */
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.webhooks.receiveproviderwebhook.execute');
        $result = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function () use ($provider, $headers, $payload): array {
            $verified = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->providers, \Billing\Infrastructure\Payments\PaymentProviderManager::class)->verifyWebhook(provider: $provider, headers: $headers, payload: $payload);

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
