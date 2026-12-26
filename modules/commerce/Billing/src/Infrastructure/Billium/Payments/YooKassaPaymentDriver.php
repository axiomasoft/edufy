<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Payments;

use Billing\Infrastructure\Billium\Fiscal\EdufyFiscalPolicySelector;
use Billium\Contracts\Data\Money;
use Billium\Contracts\Enums\ProblemCode;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Execution\Contracts\ExecutionStore;
use Billium\Execution\Contracts\Fiscal\FiscalDriver;
use Billium\Execution\Contracts\MerchantRegistry;
use Billium\Execution\Contracts\PaymentDriver;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\DriverRequest;
use Billium\Execution\Data\Fiscal\FiscalCallbackEnvelope;
use Billium\Execution\Data\Fiscal\FiscalCallbackVerification;
use Billium\Execution\Data\Fiscal\FiscalDriverCapabilities;
use Billium\Execution\Data\Fiscal\FiscalDriverResult;
use Billium\Execution\Data\Fiscal\FiscalIntentRecord;
use Billium\Execution\Data\Fiscal\FiscalLookupRequest;
use Billium\Execution\Data\Fiscal\FiscalRegisterRequest;
use Billium\Execution\Data\FrozenBinding;
use Billium\Execution\Data\InventoryPage;
use Billium\Execution\Data\LookupRequest;
use Billium\Execution\Data\MaterialSnapshot;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\ProviderEvidence;
use Billium\Execution\Data\ProviderLookupResult;
use Billium\Execution\Data\ResolvedCredentials;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Enums\Fiscal\FiscalCallbackTrustStrategy;
use Billium\Execution\Enums\Fiscal\FiscalDriverOutcomeState;
use Billium\Execution\Enums\Fiscal\FiscalOperationKind;
use Billium\Execution\Enums\Fiscal\FiscalReceiptKind;
use Billium\Execution\Enums\Fiscal\FiscalRoute;
use Billium\Execution\Enums\ProviderLookupState;
use Billium\Execution\Internal\Authority\AuthorityClaims;
use Billium\Ledger\Contracts\LedgerQueries;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use LogicException;

final readonly class YooKassaPaymentDriver implements FiscalDriver, PaymentDriver
{
    private const string API = 'https://api.yookassa.ru/v3/';

    public function __construct(private EdufyDispatchEgress $egress, private EdufyMerchantCredentials $secrets,
        private EdufyFiscalPolicySelector $fiscal, private ExecutionStore $store, private MerchantRegistry $merchants) {}

    public function driverId(): string
    {
        return 'yookassa';
    }

    public function capabilities(): FiscalDriverCapabilities
    {
        return new FiscalDriverCapabilities('yookassa', $this->contractVersion(), [FiscalRoute::PspPassthrough],
            [FiscalCallbackTrustStrategy::DriverVerified], true, false);
    }

    public function registerReceipt(FiscalRegisterRequest $request): FiscalDriverResult
    {
        // The receipt was submitted atomically with the provider payment/refund.
        return $this->receiptStatus($request->intent, $request->credentials);
    }

    public function findReceipt(FiscalLookupRequest $request): FiscalDriverResult
    {
        return $this->receiptStatus($request->intent, $request->credentials);
    }

    private function receiptStatus(FiscalIntentRecord $intent, ResolvedCredentials $credentials): FiscalDriverResult
    {
        EdufyDispatchEgress::assertTx0();
        $attempt = $this->store->attemptForOperation($intent->scope, $intent->operationRef);
        $id = $attempt ? $this->store->providerOperationId($intent->scope, $attempt->attemptRef) : null;
        if ($id === null) {
            return new FiscalDriverResult(FiscalDriverOutcomeState::Unknown);
        }
        $type = $intent->receiptKind === FiscalReceiptKind::Refund ? 'refund' : 'payment';
        $id = $this->remoteId($id, EffectKind::Capture);
        $auth = $this->secrets->material($credentials, $intent->merchantAccountRef, $credentials->purpose);
        try {
            $list = $this->http('GET', 'receipts', $auth, ['query' => [$type.'_id' => $id]]);
            $items = $list['items'] ?? [];
            if (count($items) === 1 && ($items[0]['type'] ?? null) === $type && ($items[0][$type.'_id'] ?? null) === $id
                && ($items[0]['status'] ?? null) === 'succeeded' && isset($items[0]['id'], $items[0]['fiscal_document_number'])) {
                return new FiscalDriverResult(FiscalDriverOutcomeState::Registered, $items[0]['id'], (string) $items[0]['fiscal_document_number']);
            }
        } catch (ConnectionException|RequestException) {
            return new FiscalDriverResult(FiscalDriverOutcomeState::Unknown);
        }

        return new FiscalDriverResult(FiscalDriverOutcomeState::Unknown);
    }

    public function verifyCallback(FiscalCallbackEnvelope $envelope, FiscalIntentRecord $intent): FiscalCallbackVerification
    {
        return new FiscalCallbackVerification(false, rejectionReason: 'use_authenticated_receipt_lookup');
    }

    public function contractVersion(): string
    {
        return 'yookassa.v1';
    }

    public function execute(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->dispatch($driverRequest, EffectKind::Charge);
    }

    public function authorize(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->dispatch($driverRequest, EffectKind::Authorize);
    }

    public function capture(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->dispatch($driverRequest, EffectKind::Capture);
    }

    public function voidAuthorization(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->dispatch($driverRequest, EffectKind::VoidAuthorization);
    }

    public function refund(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->dispatch($driverRequest, EffectKind::Refund);
    }

    private function dispatch(DriverRequest $r, EffectKind $kind): ProviderLookupResult
    {
        EdufyDispatchEgress::assertTx0();
        $binding = $r->binding;
        $op = $r->permit->operationRef;
        $r->capabilities->requireEffect($kind, $r->amount->currency->code, $binding->scope->environment === 'live');
        if ($r->amount->minor <= 0 || $r->amount->currency->code !== 'RUB' || $binding->driverContractVersion !== $this->contractVersion()) {
            throw new LogicException('Invalid YooKassa dispatch');
        }
        if ($kind === EffectKind::Refund) {
            $this->requireRefundFreeze($r);
        }
        $plan = $this->secrets->claims('payment', [$binding, $op]);
        $purpose = in_array($kind, [EffectKind::Charge, EffectKind::Authorize], true) ? 'new' : $kind->value;
        $auth = $this->secrets->material($r->credentials, $binding->merchantAccountRef, $purpose);
        $body = ['amount' => ['value' => $r->amount->amount(), 'currency' => 'RUB']];
        $path = 'payments';
        $metadata = ['operation' => $op, 'reference' => $r->providerReference, 'revision' => $binding->merchantRevisionRef,
            'binding' => AuthorityClaims::bindingDigest($binding), 'kind' => $kind->value];
        if ($purpose === 'new') {
            $body['capture'] = $kind === EffectKind::Charge;
            $body['payment_method_data'] = ['type' => match ($plan['method']) {
                'card', 'bank_card' => 'bank_card', 'sbp' => 'sbp', default => throw new LogicException('Unsupported payment method'),
            }];
            $body['confirmation'] = ['type' => 'redirect', 'return_url' => $plan['returnUrl']];
            $body['metadata'] = $metadata + ['originalAmount' => $r->amount->amount()];
        } else {
            $attempt = $this->store->attemptForOperation($binding->scope, $binding->rootOperationRef);
            $parent = $attempt ? $this->store->providerOperationId($binding->scope, $attempt->attemptRef) : null;
            if (! $parent) {
                throw new LogicException('Original YooKassa payment ID is required');
            }
            if ($kind === EffectKind::Refund) {
                $path = 'refunds';
                $body += ['payment_id' => $parent, 'metadata' => $metadata];
            } else {
                $path .= '/'.rawurlencode($parent).'/'.($kind === EffectKind::Capture ? 'capture' : 'cancel');
                if ($kind === EffectKind::VoidAuthorization) {
                    $body = [];
                }
            }
        }
        $route = $this->fiscal->select($plan['segment'], $plan['method'], $plan['cashRegister']);
        if ($kind !== EffectKind::VoidAuthorization) {
            $operation = match ($kind) {
                EffectKind::Charge => FiscalOperationKind::Charge, EffectKind::Refund => FiscalOperationKind::Refund,
                default => FiscalOperationKind::Capture,
            };
            $this->fiscal->requireActive($binding->scope, $binding->executionProfile, $operation, $route);
        }
        if ($kind !== EffectKind::VoidAuthorization && $route === FiscalRoute::PspPassthrough) {
            $body['receipt'] = $this->fiscal->receipt($this->fiscal->document($binding->scope, $plan['legalDocumentRef'], $r->amount));
        }

        try {
            $key = $plan['operation_key'];
            if (! is_string($key) || ! preg_match('/\A[!-~]{1,64}\z/', $key)) {
                throw new LogicException('Invalid PSP operation key');
            }
            if ($kind === EffectKind::Refund) {
                $authorization = app(LedgerQueries::class)->refundAuthorization($binding->rootOperationRef, $r->amount);
                if (($authorization['allowed'] ?? null) !== true) {
                    throw new ProblemException(ProblemCode::OperationFinancialHold, 'Ledger blocked refund before PSP dispatch');
                }
                $this->requireRefundFreeze($r);
            }
            if ($r->permit->requestDeadlineAt !== null && $r->permit->requestDeadlineAt <= new DateTimeImmutable) {
                throw new LogicException('Dispatch deadline elapsed before send');
            }
            $this->egress->requireDispatch($r, $kind);
            $object = $this->http('POST', $path, $auth, ['json' => (object) $body], $key);

            return $this->observe($object, $binding, $op, $r->providerReference, $kind, $r->capabilities, $auth);
        } catch (ConnectionException|RequestException $error) {
            return self::unknown('psp_transport_unavailable');
        }
    }

    private function requireRefundFreeze(DriverRequest $r): void
    {
        $lock = $this->secrets->claims('refund-freeze', [$r->binding, $r->permit->operationRef, $r->providerReference, $r->amount->toWire()]);
        if (($lock['state'] ?? null) !== 'frozen_pending_submit' || ! is_string($lock['freezeToken'] ?? null) || $lock['freezeToken'] === ''
            || ($lock['blocked'] ?? null) !== false || ($lock['dispute'] ?? null) !== false
            || ! is_int($lock['maxRefundableMinor'] ?? null) || $lock['maxRefundableMinor'] < $r->amount->minor) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Refund blocked before PSP dispatch');
        }
    }

    public function lookup(LookupRequest $lookupRequest): ProviderLookupResult
    {
        EdufyDispatchEgress::assertTx0();
        $r = $lookupRequest;
        $binding = $r->binding;
        $operation = $this->store->operation($binding->scope, $r->operationRef);
        if ($operation === null || $operation->binding != $binding) {
            return self::unknown('unbound_operation');
        }
        $merchant = $this->store->merchantRevision($binding->scope, $binding->merchantRevisionRef);
        $cap = $this->merchants->capabilities($merchant->capabilitySnapshotRef);
        $id = $r->providerOperationId;
        $kind = $operation->kind;
        if (in_array($kind, [EffectKind::Capture, EffectKind::VoidAuthorization], true)) {
            // YooKassa captures and cancels the existing payment. There is no separate remote child ID.
            $root = $this->store->attemptForOperation($binding->scope, $binding->rootOperationRef);
            $parent = $root ? $this->store->providerOperationId($binding->scope, $root->attemptRef) : null;
            if ($parent === null || ($id !== null && $this->remoteId($id, $kind) !== $parent)) {
                return self::unknown('original_payment_unavailable');
            }
            $id = $parent;
        }
        if ($id === null) {
            // No provider-assigned id survived dispatch. Only qualified, closed inventory can certify absence.
            return app(YooKassaAbsenceEvidenceCollector::class)->recover($this, $r, $merchant, $cap);
        }
        $auth = $this->secrets->material($r->credentials, $binding->merchantAccountRef, 'lookup');
        $remoteId = $this->remoteId($id, $kind);
        try {
            $object = $this->http('GET', ($kind === EffectKind::Refund ? 'refunds/' : 'payments/').rawurlencode($remoteId), $auth);
            if (($object['id'] ?? null) !== $remoteId) {
                return self::unknown('provider_identity_mismatch');
            }

            return $this->observe($object, $binding, $r->operationRef, $r->providerReference, $kind, $cap, $auth);
        } catch (ConnectionException|RequestException) {
            return self::unknown('lookup_unavailable');
        }
    }

    private function remoteId(string $id, EffectKind $kind): string
    {
        return in_array($kind, [EffectKind::Capture, EffectKind::VoidAuthorization], true) && str_starts_with($id, $kind->value.':')
            ? substr($id, strlen($kind->value) + 1) : $id;
    }

    private function http(string $method, string $path, array $auth, array $options = [], ?string $key = null): array
    {
        $headers = $key === null ? [] : ['Idempotence-Key' => $key, 'Idempotency-Key' => $key];
        $response = $this->egress->request($method, self::API.$path, $options + ['auth' => [$auth['shopId'], $auth['secretKey']]], $headers);
        $response->throw();
        if (! $response->successful() || ! is_array($response->json())) {
            throw new LogicException('Invalid provider response');
        }

        return $response->json();
    }

    private function observe(array $object, FrozenBinding $binding, string $op, string $reference, EffectKind $kind,
        CapabilitySnapshot $cap, array $auth): ProviderLookupResult
    {
        $child = in_array($kind, [EffectKind::Capture, EffectKind::VoidAuthorization], true);
        $meta = $object['metadata'] ?? [];
        if (($meta['binding'] ?? null) !== AuthorityClaims::bindingDigest($binding)
            || ($meta['operation'] ?? null) !== ($child ? $binding->rootOperationRef : $op)
            || (! $child && ($meta['reference'] ?? null) !== $reference)) {
            return self::unknown('provider_binding_mismatch');
        }
        $payment = $kind === EffectKind::Refund
            ? $this->http('GET', 'payments/'.rawurlencode($object['payment_id']), $auth) : $object;
        if (($payment['recipient']['account_id'] ?? null) !== $auth['shopId']
            || ($payment['metadata']['binding'] ?? null) !== $meta['binding']
            || ($payment['test'] ?? null) !== ($binding->scope->environment === 'test')) {
            return self::unknown('foreign_payment_account');
        }
        if ($kind === EffectKind::Refund && (($object['payment_id'] ?? null) !== ($payment['id'] ?? null)
            || ($payment['metadata']['operation'] ?? null) !== $binding->rootOperationRef)) {
            return self::unknown('foreign_refund_payment');
        }
        $id = $child ? $kind->value.':'.$object['id'] : $object['id'];
        $material = ['id' => $id, 'operation' => $op, 'reference' => $reference, 'binding' => $meta['binding'],
            'kind' => $kind->value, 'status' => $object['status'], 'amount' => $object['amount'],
            'originalAmount' => $payment['metadata']['originalAmount'] ?? $payment['amount']['value'],
            'authorizationExpiresAt' => $payment['expires_at'] ?? null,
            'cancelParty' => $object['cancellation_details']['party'] ?? null,
            'paymentStatus' => $payment['status'], 'paymentAmount' => $payment['amount'],
            'refunded' => $payment['refunded_amount'] ?? ['value' => '0.00', 'currency' => 'RUB']];
        $evidence = $this->secrets->evidence($binding->scope, 'yookassa', $binding->merchantAccountRef,
            'psp:'.hash('sha256', EdufyMerchantCredentials::json($material)), $material);
        $snapshot = $this->normalize($evidence, $cap);

        return new ProviderLookupResult($snapshot->normalizedStatus === 'pending' ? ProviderLookupState::Pending : ProviderLookupState::Found,
            $evidence, $snapshot, null, null, null);
    }

    public function normalize(ProviderEvidence $providerEvidence, CapabilitySnapshot $capabilitySnapshot): MaterialSnapshot
    {
        $p = $this->secrets->verified($providerEvidence, 'yookassa', $capabilitySnapshot->merchantAccountRef);
        $kind = EffectKind::from($p['kind']);
        $amount = Money::parse($p['amount']['value'], $p['amount']['currency']);
        $payment = Money::parse($p['paymentAmount']['value'], $p['paymentAmount']['currency']);
        $original = Money::parse($p['originalAmount'], $p['paymentAmount']['currency']);
        $refunded = Money::parse($p['refunded']['value'], $p['refunded']['currency']);
        $zero = new Money(0, $amount->currency);
        $status = match ($p['status']) {
            'succeeded' => $kind === EffectKind::VoidAuthorization ? 'pending' : 'succeeded',
            'waiting_for_capture' => $kind === EffectKind::Authorize ? 'succeeded' : 'pending',
            'canceled' => $kind === EffectKind::VoidAuthorization && $p['cancelParty'] === 'merchant' ? 'succeeded' : 'declined',
            'pending' => 'pending',
            default => throw new LogicException('Unknown YooKassa status'),
        };
        $voided = $kind === EffectKind::VoidAuthorization && $status === 'succeeded' && $p['status'] === 'canceled';
        $authorized = in_array($p['paymentStatus'], ['waiting_for_capture', 'succeeded'], true) || $voided;

        return new MaterialSnapshot($p['operation'], $kind, $providerEvidence->merchantAccountRef, $amount->currency->code,
            $authorized ? $original : $zero, $p['paymentStatus'] === 'succeeded' ? $payment : $zero,
            $refunded, $voided ? $payment : $zero, $status, null, $p['id'], $providerEvidence->payloadDigest,
            [$providerEvidence->evidenceRef], $providerEvidence->receivedAt, $p['id'], $p['binding'], $p['reference'],
            match ($status) {
                'succeeded' => $kind === EffectKind::Authorize ? $original : $amount, 'declined' => $zero, default => null
            },
            $kind === EffectKind::Authorize && isset($p['authorizationExpiresAt']) ? new DateTimeImmutable($p['authorizationExpiresAt']) : null);
    }

    public function inventory(MerchantRevision $merchantRevision, ResolvedCredentials $resolvedCredentials, DateTimeImmutable $from, ?string $cursor): InventoryPage
    {
        EdufyDispatchEgress::assertTx0();
        $m = $merchantRevision;
        $auth = $this->secrets->material($resolvedCredentials, $m->merchantAccountRef, 'inventory');
        $window = $this->secrets->claims('inventory', [$m, $from]);
        $cap = $this->merchants->capabilities($m->capabilitySnapshotRef);
        $position = $cursor === null ? ['payments', null] : json_decode($cursor, true, flags: JSON_THROW_ON_ERROR);
        [$resource, $token] = $position;
        if (! in_array($resource, ['payments', 'refunds'], true)) {
            throw new LogicException('Invalid inventory cursor');
        }
        $page = $this->http('GET', $resource, $auth, ['query' => array_filter(['created_at.gte' => $from->format('Y-m-d\TH:i:s.uP'),
            'created_at.lte' => $window['coverageThrough'], 'cursor' => $token], static fn ($v) => $v !== null)]);
        if (! isset($page['items']) || ! is_array($page['items']) || ! array_is_list($page['items']) || ($page['type'] ?? null) !== 'list') {
            throw new LogicException('Incomplete inventory response');
        }
        $evidence = [];
        foreach ($page['items'] as $object) {
            $meta = $object['metadata'] ?? [];
            $operation = $this->store->operation($m->scope, $meta['operation'] ?? '');
            if (! $operation || $operation->binding->merchantRevisionRef !== $m->revisionRef
                || ($resource === 'refunds') !== ($operation->kind === EffectKind::Refund)) {
                throw new LogicException('Unclassified operation in merchant inventory');
            }
            $result = $this->observe($object, $operation->binding, $operation->operationRef, $meta['reference'], $operation->kind, $cap, $auth);
            $evidence[] = $result->evidence ?? throw new LogicException('Unauthenticated inventory item');
        }
        $next = isset($page['next_cursor']) ? [$resource, $page['next_cursor']] : ($resource === 'payments' ? ['refunds', null] : null);
        $pageDigest = hash('sha256', EdufyMerchantCredentials::json([$position, array_column($evidence, 'payloadDigest'), $next]));
        if (! in_array($pageDigest, $window['pageDigests'] ?? [], true)) {
            throw new LogicException('Inventory page differs from the authenticated provider export');
        }

        return new InventoryPage($evidence, $next === null ? null : json_encode($next, JSON_THROW_ON_ERROR),
            $next === null ? $window['watermark'] : null, $next === null, $m->merchantAccountRef, $cap->qualificationEvidenceRef);
    }

    public static function unknown(string $reason): ProviderLookupResult
    {
        return new ProviderLookupResult(ProviderLookupState::Unavailable, null, null, null, $reason, null);
    }
}
