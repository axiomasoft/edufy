<?php

declare(strict_types=1);

namespace Billing\Presentation\Http;

use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Infrastructure\BilliumRust\AtolFiscalClient;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\HostAuthorityCredentials;
use Billing\Infrastructure\BilliumRust\SellerTenantSelection;
use Billing\Infrastructure\BilliumRust\TransactionGuard;
use Billing\Infrastructure\BilliumRust\YooKassaClient;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Billium\Laravel\Wire\SignedTransport;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\IpUtils;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

final readonly class PaymentWebhookController
{
    public function __construct(private ReceiveProviderWebhook|false|null $receive = null) {}

    public function __invoke(Request $request, string $provider): JsonResponse
    {
        OwnerAdmission::require('commerce.billing.receive_webhook');
        if (in_array($provider, ['yookassa', 'atol'], true)) {
            return $this->billiumRust($request, $provider);
        }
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

    private function billiumRust(Request $request, string $provider): JsonResponse
    {
        TransactionGuard::assertTx0();
        $raw = $request->getContent();
        if ($provider === 'yookassa' && ! IpUtils::checkIp($request->ip() ?? '', (array) config('edufy-billing-host.execution.yookassa_ips', []))) {
            return response()->json(['message' => 'Untrusted callback source'], 403);
        }
        $signature = (string) $request->header('X-Atol-Signature');
        if ($provider === 'atol' && ! app(AtolFiscalClient::class)->authenticated($raw, $signature)) {
            return response()->json(['message' => 'Invalid fiscal callback signature'], 403);
        }
        $data = $provider === 'atol' ? AtolFiscalClient::decode($raw) : json_decode($raw, true);
        if (! is_array($data) || ($provider === 'atol' && ! is_string($data['external_id'] ?? null))) {
            return response()->json(['message' => 'Invalid callback'], 400);
        }
        $config = app(EdufyBilliumRustConfig::class);
        $seller = (string) (config('edufy-billing-host.execution.callback_seller') ?? $config->defaultSellerRef);
        $selection = SellerTenantSelection::forSeller($seller);

        return app(TenantRuntime::class)->run($selection, new Purpose('billing:callback'), function () use ($config, $seller, $data, $raw, $provider) {
            if ($provider === 'yookassa') {
                return $this->yooKassa($config, $seller, $data, $raw);
            }

            return $this->atol($data, $raw);
        });
    }

    private function yooKassa(EdufyBilliumRustConfig $config, string $seller, array $notification, string $raw): JsonResponse
    {
        $object = is_array($notification['object'] ?? null) ? $notification['object'] : [];
        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
        if (($notification['type'] ?? null) !== 'notification'
            || ! is_string($object['id'] ?? null)
            || ! is_string($metadata['operation'] ?? null) || trim($metadata['operation']) === ''
            || ! in_array($metadata['kind'] ?? null, ['charge', 'refund'], true)) {
            return response()->json(['message' => 'Missing payment identity'], 400);
        }
        $digest = hash('sha256', $raw);
        $archive = 'billium/callbacks/'.$digest;
        if (! Storage::disk('local')->put($archive, Crypt::encryptString($raw))) {
            throw new LogicException('Callback custody archive unavailable');
        }
        $auth = app(HostAuthorityCredentials::class)->claims('callback-auth', [$seller, $metadata['operation']]);
        $verified = app(YooKassaClient::class)->lookup(
            $metadata['kind'] === 'refund' ? 'refund' : 'payment',
            $object['id'],
            ['shopId' => $auth['shopId'], 'secretKey' => $auth['secretKey']],
        );
        if ($verified === null) {
            return response()->json(['message' => 'Awaiting authenticated provider evidence'], 503);
        }
        $binding = $verified['metadata'] ?? [];
        if (($binding['operation'] ?? null) !== $metadata['operation']
            || ($binding['kind'] ?? null) !== $metadata['kind']
            || ($binding['seller_ref'] ?? null) !== $seller) {
            return response()->json(['message' => 'Payment identity mismatch'], 409);
        }
        $outcome = match ($verified['status'] ?? null) {
            'succeeded' => 'confirmed',
            'canceled' => 'declined',
            default => null,
        };
        if ($outcome === null) {
            return response()->json(['pending' => true]);
        }
        $money = YooKassaClient::parseMoney($verified['amount'] ?? null);
        if (! $money['ok'] || ! is_int($money['amount_minor']) || $money['amount_minor'] <= 0) {
            return response()->json(['message' => 'Missing verified payment amount'], 503);
        }
        $observationRef = 'obs:yookassa:'.$digest;
        $commandKey = 'obs-yookassa-'.$digest;
        $epoch = $config->authorityEpochFor($seller);
        $payload = [
            'commandKey' => $commandKey,
            'provider' => 'yookassa',
            'operation_ref' => $binding['operation'],
            'external_payment_ref' => (string) $verified['id'],
            'observation_ref' => $observationRef,
            'action' => $binding['kind'] === 'refund' ? 'refund' : 'execute',
            'outcome' => $outcome,
            'money' => ['currency' => $money['currency'], 'minor' => (string) $money['amount_minor']],
        ];
        $response = app(SignedTransport::class)->request('observations', $seller, $epoch, $payload, $commandKey, $binding['operation']);

        return response()->json([
            'duplicate' => (bool) ($response['corroborated'] ?? false),
            'webhook_id' => $observationRef,
        ]);
    }

    private function atol(array $data, string $raw): JsonResponse
    {
        $event = hash('sha256', $raw);
        $archive = 'billium/callbacks/atol-'.$event;
        if (! Storage::disk('local')->put($archive, Crypt::encryptString($raw))) {
            throw new LogicException('Callback custody archive unavailable');
        }
        $state = match ($data['status'] ?? null) {
            'done' => 'registered',
            'wait' => 'submitted',
            'fail' => 'intervention',
            default => 'unknown',
        };
        DB::connection((string) config('billium_rust.connection', 'commerce'))
            ->table('commerce.bil_payment_webhooks')
            ->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'provider' => 'atol',
                'external_event_id' => $event,
                'payload' => json_encode([
                    'external_id' => $data['external_id'],
                    'uuid' => $data['uuid'] ?? null,
                    'status' => $data['status'] ?? null,
                    'state' => $state,
                    'fiscal_document_number' => $data['payload']['fiscal_document_number'] ?? null,
                    'archive_ref' => $archive,
                ], JSON_THROW_ON_ERROR),
                'status' => 'received',
            ]);

        return response()->json(['webhook_id' => $event, 'state' => $state]);
    }
}
