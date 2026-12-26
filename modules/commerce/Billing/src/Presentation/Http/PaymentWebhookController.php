<?php

declare(strict_types=1);

namespace Billing\Presentation\Http;

use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Infrastructure\Billium\Fiscal\AtolFiscalDriver;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyExecutionReadiness;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billing\Infrastructure\Billium\Payments\YooKassaPaymentDriver;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Database\BilliumSchema;
use Billium\Core\Database\RlsSessionContext;
use Billium\Execution\Contracts\CallbackCustody;
use Billium\Execution\Contracts\EvidenceReducer;
use Billium\Execution\Contracts\ExecutionStore;
use Billium\Execution\Contracts\Fiscal\FiscalOrchestrator;
use Billium\Execution\Contracts\MerchantCredentials;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\Fiscal\FiscalCallbackEnvelope;
use Billium\Execution\Data\LookupRequest;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Enums\Fiscal\FiscalCallbackTrustStrategy;
use Billium\Execution\Enums\ReductionDisposition;
use DateTimeImmutable;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
            return $this->billium($request, $provider);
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

    private function billium(Request $request, string $provider): JsonResponse
    {
        EdufyDispatchEgress::assertTx0();
        $raw = $request->getContent();
        if ($provider === 'yookassa' && ! IpUtils::checkIp($request->ip() ?? '', config('edufy-billing-host.execution.yookassa_ips'))) {
            return response()->json(['message' => 'Untrusted callback source'], 403);
        }
        $signature = (string) $request->header('X-Atol-Signature');
        if ($provider === 'atol' && ! app(AtolFiscalDriver::class)->authenticated($raw, $signature)) {
            return response()->json(['message' => 'Invalid fiscal callback signature'], 403);
        }
        $data = $provider === 'atol' ? AtolFiscalDriver::decode($raw) : json_decode($raw, true);
        if (! is_array($data) || ($provider === 'atol' && ! is_string($data['external_id'] ?? null))) {
            return response()->json(['message' => 'Invalid callback'], 400);
        }
        $seller = config('edufy-billing-host.execution.callback_seller') ?? config('edufy-billing-host.default_seller_ref');
        $namespace = config('edufy-billing-host.execution.callback_namespace');
        $actor = config('edufy-billing-host.financial_session_authority.actor_ref');
        if (! $namespace || ! $actor) {
            return response()->json(['message' => 'Financial callback route unavailable'], 503);
        }
        $scope = new ExecutionScope(config('billium.installation_ref'), $seller, config('edufy-billing-host.environment'), $namespace);
        $selection = EdufyExecutionReadiness::sellerSelection($seller);

        // Run under the host worker's independently authenticated financial lease.
        $guard = Auth::guard();
        $previous = $guard->user();
        $guard->setUser(new GenericUser(['id' => $actor]));
        try {
            return app(TenantRuntime::class)->run($selection, new Purpose('billing:callback'), function () use ($scope, $data, $raw, $provider, $signature) {
                if ($provider === 'yookassa') {
                    return $this->payment($scope, $data, $raw);
                }
                $event = hash('sha256', $raw);
                $record = app(FiscalOrchestrator::class)->ingestCallback(new FiscalCallbackEnvelope($scope,
                    $data['external_id'], 'atol', app(AtolFiscalDriver::class)->contractVersion(), $event,
                    FiscalCallbackTrustStrategy::HmacSignature, $signature, ['raw' => $raw], new DateTimeImmutable));

                return response()->json(['webhook_id' => $event, 'state' => $record->state->value]);
            });
        } finally {
            if ($previous === null) {
                $guard->forgetUser();
            } else {
                $guard->setUser($previous);
            }
        }
    }

    private function payment(ExecutionScope $scope, array $notification, string $raw): JsonResponse
    {
        $object = $notification['object'] ?? [];
        $metadata = $object['metadata'] ?? [];
        if (($notification['type'] ?? null) !== 'notification' || ! is_string($object['id'] ?? null)
            || ! is_string($metadata['operation'] ?? null) || ! is_string($metadata['revision'] ?? null)) {
            return response()->json(['message' => 'Missing payment identity'], 400);
        }
        $store = app(ExecutionStore::class);
        $op = $store->operation($scope, $metadata['operation']);
        if (! $op || $op->binding->merchantRevisionRef !== $metadata['revision'] || $op->binding->driverId !== 'yookassa') {
            return response()->json(['message' => 'Unknown payment identity'], 409);
        }
        $attempt = $store->attemptForOperation($scope, $op->operationRef);
        if (! $attempt || $attempt->providerReference !== ($metadata['reference'] ?? null)) {
            return response()->json(['message' => 'Foreign payment attempt'], 409);
        }
        // Capture and cancellation notifications carry the original authorization's metadata.
        if ($op->kind === EffectKind::Authorize && in_array($object['status'] ?? '', ['succeeded', 'canceled'], true)) {
            $kind = $object['status'] === 'succeeded' ? EffectKind::Capture : EffectKind::VoidAuthorization;
            $db = DB::connection(config('billium.connection'));
            $caller = app(CallerContext::class)->current();
            $children = $db->transaction(function () use ($db, $caller, $scope, $op, $kind) {
                RlsSessionContext::apply($db, $caller, ['billium.intent_owner_namespace' => $scope->intentOwnerNamespace]);

                return $db->table(BilliumSchema::qualify('billium_execution_operation'))
                    ->where('installation_ref', $scope->installationRef)->where('seller_ref', $scope->sellerRef)
                    ->where('environment', $scope->environment)->where('intent_owner_namespace', $scope->intentOwnerNamespace)
                    ->where('root_operation_ref', $op->operationRef)->where('kind', $kind->value)
                    ->limit(2)->pluck('operation_ref');
            });
            if ($children->count() > 1 || ($children->isEmpty() && $kind === EffectKind::Capture)) {
                return response()->json(['message' => 'Payment child requires reconciliation'], 409);
            }
            if ($children->isNotEmpty()) {
                $child = $store->operation($scope, $children->first());
                $childAttempt = $child ? $store->attemptForOperation($scope, $child->operationRef) : null;
                if ($child?->binding != $op->binding || ! $childAttempt?->startedAt) {
                    return response()->json(['message' => 'Unknown payment child'], 409);
                }
                $op = $child;
                $attempt = $childAttempt;
            }
        }
        $merchant = $store->merchantRevision($scope, $metadata['revision']);
        $result = app(YooKassaPaymentDriver::class)->lookup(new LookupRequest($op->binding, $op->operationRef,
            $attempt->providerReference, $object['id'], app(MerchantCredentials::class)->resolve($merchant, 'lookup')));
        if (! $result->evidence) {
            return response()->json(['message' => 'Awaiting authenticated provider evidence'], 503);
        }
        $digest = hash('sha256', $raw);
        $archive = 'billium/callbacks/'.$digest;
        if (! Storage::disk('local')->put($archive, Crypt::encryptString($raw))) {
            throw new LogicException('Callback custody archive unavailable');
        }
        $authority = app(EdufyMerchantCredentials::class);
        $material = $authority->verified($result->evidence, 'yookassa', $merchant->merchantAccountRef);
        $evidence = $authority->evidence($scope, 'yookassa', $merchant->merchantAccountRef,
            'callback:'.$digest.':'.$result->evidence->payloadDigest, $material, $archive);
        $custody = app(CallbackCustody::class)->receive($scope, $merchant->revisionRef, $op->operationRef, $evidence)->orThrow();
        $reduced = app(EvidenceReducer::class)->reduce($custody->body['commandKey']);
        if (in_array($reduced->disposition, [ReductionDisposition::Quarantined, ReductionDisposition::Unmatched], true)) {
            return response()->json(['message' => 'Payment evidence requires reconciliation'], 409);
        }
        app(FiscalOrchestrator::class)->syncActualEffectsForRoot($scope, $op->rootOperationRef, $op->binding->executionProfile);

        return response()->json(['duplicate' => $reduced->disposition === ReductionDisposition::Duplicate,
            'webhook_id' => $evidence->evidenceRef]);
    }
}
