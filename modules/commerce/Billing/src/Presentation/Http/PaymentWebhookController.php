<?php

declare(strict_types=1);

namespace Billing\Presentation\Http;

use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;

final readonly class PaymentWebhookController
{
    public function __construct(private ReceiveProviderWebhook|false|null $receive = null) {}

    public function __invoke(Request $request, string $provider): JsonResponse
    {
        OwnerAdmission::require('commerce.billing.receive_webhook');
        try {
            $result = OwnerAdmission::resolve($this->receive, ReceiveProviderWebhook::class)->execute(
                provider: $provider,
                headers: $request->headers->all(),
                payload: ModelSnapshot::assertStringKeys($request->all()),
            );
        } catch (LogicException) {
            return response()->json(['message' => 'Payment provider unavailable.'], status: 503);
        }

        return response()->json([
            'duplicate' => $result['duplicate'],
            'webhook_id' => $result['webhook_id'],
        ]);
    }
}
