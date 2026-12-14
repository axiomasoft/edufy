<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Payments\CheckoutPaymentStatus;
use Billing\Contracts\Payments\CheckoutRefundRequest;
use Billing\Contracts\Payments\CheckoutRefundStatus;
use Billium\Laravel\EventFeedClient;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ProblemException;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Closure;
use DateTimeZone;
use DomainException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Ramsey\Uuid\Uuid;
use Tenant\Contracts\Runtime\TenantRuntime;
use Throwable;
use UnexpectedValueException;

/**
 * Billium-Rust payment facade implementing the 4-step acquisition saga (S03 §2.2).
 *
 * Step 0 atomically commits `commerce.bil_acquisitions(state='requested')` (with immutable
 * `replay_payload`, `acquisition_kind`, and `shadow_only`) + mandatory `carrier_outbox` entry
 * BEFORE the first Rust call.
 *
 * Steps 1–3 call Billium-Rust inline (< 3s) with deterministic command keys, causation_ref,
 * and exact Rust wire schemas (`Composite` invoice, `DeclareSettlementIntent`, `dispatchPayment`).
 * Step 4 (PSP/PDF/ATOL egress) NEVER executes inside PHP-FPM; it runs strictly via PullHostSpiWorker.
 */
final readonly class BilliumRustPaymentFacade implements BillingPaymentPort
{
    public const string STEP_INVOICE = 'invoice';
    public const string STEP_INTENT = 'intent';
    public const string STEP_ADMIT = 'admit';
    public const string STEP_REFUND_ADMIT = 'refund_admit';

    public const string KIND_ACQUIRING = 'acquiring';
    public const string KIND_B2B_INVOICE = 'b2b_invoice';
    public const string KIND_REFUND = 'refund';

    /** @var array<string, list<string>> */
    public const array ALLOWED_TRANSITIONS = [
        'invoiced' => ['requested', 'invoiced', 'unknown'],
        'intent_declared' => ['invoiced', 'intent_declared', 'unknown'],
        'admitted' => ['requested', 'invoiced', 'intent_declared', 'unknown', 'admitted'],
        'dispatched' => ['admitted', 'dispatched'],
        'unknown' => ['requested', 'invoiced', 'intent_declared', 'unknown'],
        'succeeded' => ['admitted', 'dispatched', 'unknown', 'succeeded'],
        'failed' => ['admitted', 'dispatched', 'failed'],
        'compensated' => ['requested', 'invoiced', 'intent_declared', 'admitted', 'unknown', 'compensated'],
    ];

    /**
     * @param ?Closure(CheckoutPaymentRequest|CheckoutRefundRequest|string|null): array{seller_ref: string, authority_epoch: int, billing_account_ref?: string} $sellerResolver
     * @param ?Closure(array<string, mixed>, array<string, mixed>): array<string, mixed> $commitStep0
     * @param ?Closure(string, string, int, array<string, mixed>, list<string>): ?array<string, mixed> $updateSaga
     * @param ?Closure(string, string): ?array<string, mixed> $findSaga
     * @param ?Closure(CheckoutRefundRequest, string): void $refundFreezeVerifier
     */
    public function __construct(
        private ReceivablesClient $receivables,
        private ExecutionTaskClient $execution,
        private ReceiptRecoveryClient $recovery,
        private EdufyBilliumRustConfig $config,
        private ?TenantRuntime $tenant = null,
        private ?EventFeedClient $events = null,
        private ?Closure $sellerResolver = null,
        private ?Closure $commitStep0 = null,
        private ?Closure $updateSaga = null,
        private ?Closure $findSaga = null,
        private ?ConnectionInterface $db = null,
        private ?Closure $refundFreezeVerifier = null,
    ) {}

    public static function commandKey(string $acquisitionId, string $step): string
    {
        return 'sha256:'.hash('sha256', $acquisitionId.':'.$step);
    }

    public static function acquisitionIdFor(string $sellerRef, string $paymentReference): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy:bil_acquisition:'.$sellerRef.':'.$paymentReference)->toString();
    }

    public static function executionIdFor(string $acquisitionId, string $paymentReference): string
    {
        return 'exec:'.$acquisitionId.':'.$paymentReference;
    }

    public static function obligationRefFor(string $paymentReference): string
    {
        return 'debt:'.$paymentReference;
    }

    public static function invoiceRefFor(string $paymentReference): string
    {
        return 'invoice:'.$paymentReference;
    }

    public static function intentRefFor(string $paymentReference): string
    {
        return 'intent:'.$paymentReference;
    }

    /**
     * Exact `Composite` payload matching `crates/billium-api/src/adapters/host/receivables.rs:66–115`
     * and `crates/billium-ledger/src/application/mod.rs` (`serde(rename_all = "camelCase", deny_unknown_fields)`).
     *
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    public static function buildIssueInvoiceForObligationInput(array $replay): array
    {
        $billingAccountRef = self::requireNonEmptyString($replay, 'billing_account_ref');
        $obligationRef = self::requireNonEmptyString($replay, 'obligation_ref');
        $customerRef = self::requireNonEmptyString($replay, 'customer_ref');
        $componentRef = self::requireNonEmptyString($replay, 'component_ref');
        $invoiceRef = self::requireNonEmptyString($replay, 'invoice_ref');
        $currency = self::requireNonEmptyString($replay, 'currency');
        $amountMinor = self::requirePositiveInt($replay, 'amount_minor');
        $taxMinor = self::requireNonNegativeInt($replay, 'tax_minor');
        if ($taxMinor > $amountMinor) {
            throw new DomainException('Invoice tax_minor cannot exceed amount_minor.');
        }
        $termsDigest = self::requireNonEmptyString($replay, 'terms_digest');
        if (preg_match('/\Asha256:[0-9a-f]{64}\z/', $termsDigest) !== 1) {
            throw new DomainException('Invalid terms_digest for RecordObligation.');
        }
        $lines = is_array($replay['lines'] ?? null) ? array_values($replay['lines']) : [];

        return [
            'recordObligation' => [
                'billingAccountRef' => $billingAccountRef,
                'obligationRef' => $obligationRef,
                'basisRef' => 'checkout:'.$obligationRef,
                'customerRef' => $customerRef,
                'componentRef' => $componentRef,
                'money' => [
                    'currency' => $currency,
                    'minor' => (string) $amountMinor,
                ],
                'termsDigest' => $termsDigest,
                'priceVersionRef' => null,
                'taxSnapshotRef' => null,
                'duePolicy' => null,
            ],
            'createInvoice' => [
                'billingAccountRef' => $billingAccountRef,
                'invoiceRef' => $invoiceRef,
                'customerRef' => $customerRef,
                'lines' => [
                    [
                        'obligationRef' => $obligationRef,
                        'taxMinor' => (string) $taxMinor,
                        'snapshot' => [
                            'orderRef' => (string) ($replay['order_ref'] ?? ''),
                            'orderNumber' => (string) ($replay['order_number'] ?? ''),
                            'paymentRef' => (string) ($replay['payment_ref'] ?? ''),
                            'orderLines' => $lines,
                        ],
                    ],
                ],
                'snapshot' => [
                    'acquisitionId' => (string) ($replay['acquisition_id'] ?? ''),
                    'acquisitionKind' => (string) ($replay['acquisition_kind'] ?? self::KIND_ACQUIRING),
                    'documentProfile' => (string) ($replay['document_profile'] ?? 'ru_b2c_individual'),
                    'closingAct' => (bool) ($replay['closing_act'] ?? false),
                    'orderRef' => (string) ($replay['order_ref'] ?? ''),
                    'orderNumber' => (string) ($replay['order_number'] ?? ''),
                    'paymentRef' => (string) ($replay['payment_ref'] ?? ''),
                    'customerEmail' => is_string($replay['customer_email'] ?? null) ? $replay['customer_email'] : null,
                    'placedAt' => (string) ($replay['placed_at'] ?? ''),
                    'billingAccountRef' => $billingAccountRef,
                    'lines' => $lines,
                ],
            ],
            'issueInvoice' => [
                'billingAccountRef' => $billingAccountRef,
                'invoiceRef' => $invoiceRef,
                'expectedRevision' => 1,
            ],
        ];
    }

    /**
     * Exact `DeclareSettlementIntent` payload matching `crates/billium-ledger/src/application/settlements.rs:7–18`.
     *
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    public static function buildDeclareSettlementIntentInput(array $replay): array
    {
        return [
            'billingAccountRef' => self::requireNonEmptyString($replay, 'billing_account_ref'),
            'businessIntentRef' => self::requireNonEmptyString($replay, 'intent_ref'),
            'currency' => self::requireNonEmptyString($replay, 'currency'),
            'obligationRefs' => [self::requireNonEmptyString($replay, 'obligation_ref')],
            'policyVersion' => 'pro_rata_open/1',
        ];
    }

    /**
     * Exact `dispatchPayment` payload matching `crates/billium-api/src/adapters/host/host_tasks.rs:32–46`.
     * Never includes raw merchant secrets or refund freeze tokens.
     *
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    public static function buildAdmitPaymentExecutionInput(array $replay, ?string $invoiceRefOverride = null): array
    {
        $kind = (string) ($replay['acquisition_kind'] ?? self::KIND_ACQUIRING);
        if ($kind === self::KIND_REFUND) {
            return [
                'provider' => self::requireNonEmptyString($replay, 'provider'),
                'execution_id' => self::requireNonEmptyString($replay, 'execution_id'),
                'operation_kind' => 'refund',
                'acquisition_id' => self::requireNonEmptyString($replay, 'acquisition_id'),
                'refund_ref' => self::requireNonEmptyString($replay, 'payment_ref'),
                'original_payment_ref' => self::requireNonEmptyString($replay, 'original_payment_ref'),
                'order_ref' => (string) ($replay['order_ref'] ?? ''),
                'amount_minor' => self::requirePositiveInt($replay, 'amount_minor'),
                'currency' => self::requireNonEmptyString($replay, 'currency'),
                'reason' => (string) ($replay['reason'] ?? ''),
                'requested_at' => (string) ($replay['requested_at'] ?? ''),
                'shadow_only' => (bool) ($replay['shadow_only'] ?? false),
            ];
        }

        return [
            'provider' => self::requireNonEmptyString($replay, 'provider'),
            'execution_id' => self::requireNonEmptyString($replay, 'execution_id'),
            'operation_kind' => 'charge',
            'acquisition_id' => self::requireNonEmptyString($replay, 'acquisition_id'),
            'operation_ref' => self::requireNonEmptyString($replay, 'payment_ref'),
            'order_ref' => (string) ($replay['order_ref'] ?? ''),
            'invoice_ref' => $invoiceRefOverride ?? self::requireNonEmptyString($replay, 'invoice_ref'),
            'intent_ref' => self::requireNonEmptyString($replay, 'intent_ref'),
            'billing_account_ref' => self::requireNonEmptyString($replay, 'billing_account_ref'),
            'customer_ref' => self::requireNonEmptyString($replay, 'customer_ref'),
            'amount_minor' => self::requirePositiveInt($replay, 'amount_minor'),
            'currency' => self::requireNonEmptyString($replay, 'currency'),
            'shadow_only' => (bool) ($replay['shadow_only'] ?? false),
        ];
    }

    /**
     * Exact `AdjustObligation` payload matching `crates/billium-ledger/src/application/corrections.rs:9–20`.
     *
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    public static function buildAdjustObligationInput(array $replay, string $obligationRef): array
    {
        $acquisitionId = self::requireNonEmptyString($replay, 'acquisition_id');
        $amountMinor = self::requirePositiveInt($replay, 'amount_minor');

        return [
            'billingAccountRef' => self::requireNonEmptyString($replay, 'billing_account_ref'),
            'adjustmentRef' => 'adj:'.$acquisitionId,
            'obligationRef' => $obligationRef,
            'money' => [
                'currency' => self::requireNonEmptyString($replay, 'currency'),
                'minor' => (string) (-$amountMinor),
            ],
            'causeRef' => 'acquisition_saga_compensation:'.$acquisitionId,
        ];
    }

    /**
     * Exact `IssueCreditNote` payload matching `crates/billium-ledger/src/application/corrections.rs:59–74`.
     *
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    public static function buildIssueCreditNoteInput(array $replay, string $invoiceRef): array
    {
        $acquisitionId = self::requireNonEmptyString($replay, 'acquisition_id');
        $amountMinor = self::requirePositiveInt($replay, 'amount_minor');

        return [
            'billingAccountRef' => self::requireNonEmptyString($replay, 'billing_account_ref'),
            'creditNoteRef' => 'cn:'.$acquisitionId,
            'invoiceRef' => $invoiceRef,
            'mode' => 'reverse_allocations',
            'lines' => [
                [
                    'obligationRef' => self::requireNonEmptyString($replay, 'obligation_ref'),
                    'money' => [
                        'currency' => self::requireNonEmptyString($replay, 'currency'),
                        'minor' => (string) $amountMinor,
                    ],
                ],
            ],
            'reason' => 'acquisition_saga_compensation',
            'legalDocumentRef' => null,
        ];
    }

    /**
     * Exact `ReverseAllocation` payload:
     * - For migrated legacy 39cf0ef4 receipts: `{legacy_digest, originalEntryRef}` (`receipt_lookup.rs:227–239`).
     * - For native Rust allocations: `ReverseAllocation` (`settlements.rs:98–109`).
     *
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    public static function buildReverseAllocationInput(array $replay, string $allocationRef, ?string $legacyDigest = null): array
    {
        if ($legacyDigest !== null && $legacyDigest !== '') {
            return [
                'legacy_digest' => $legacyDigest,
                'originalEntryRef' => $allocationRef,
            ];
        }

        $acquisitionId = self::requireNonEmptyString($replay, 'acquisition_id');

        return [
            'billingAccountRef' => self::requireNonEmptyString($replay, 'billing_account_ref'),
            'reversalRef' => 'rev:'.$acquisitionId,
            'originalEntryRef' => $allocationRef,
            'remainder' => null,
            'cause' => 'acquisition_saga_compensation',
        ];
    }

    public function initiateAcquiringPayment(CheckoutPaymentRequest $request): CheckoutPaymentStatus
    {
        $this->assertValidLines($request);
        $scope = $this->resolveScope($request);
        $sellerRef = $scope['seller_ref'];
        $authorityEpoch = $scope['authority_epoch'];
        $billingAccountRef = $scope['billing_account_ref'] ?? ($request->customerRef ?? 'account:'.$request->paymentReference);
        $shadowOnly = $this->isShadowOnly();

        $acquisitionId = self::acquisitionIdFor($sellerRef, $request->paymentReference);
        $executionId = self::executionIdFor($acquisitionId, $request->paymentReference);
        $replay = $this->buildCheckoutReplayPayload(
            request: $request,
            acquisitionId: $acquisitionId,
            sellerRef: $sellerRef,
            authorityEpoch: $authorityEpoch,
            billingAccountRef: $billingAccountRef,
            acquisitionKind: self::KIND_ACQUIRING,
            executionId: $executionId,
            shadowOnly: $shadowOnly,
            documentProfile: 'ru_b2c_individual',
            closingAct: false,
        );

        // Step 0: Commit local Commerce saga row + mandatory outbox BEFORE any Rust network call.
        $saga = $this->persistStep0(
            [
                'acquisition_id' => $acquisitionId,
                'seller_ref' => $sellerRef,
                'authority_epoch' => $authorityEpoch,
                'acquisition_kind' => self::KIND_ACQUIRING,
                'shadow_only' => $shadowOnly,
                'order_ref' => $request->orderRef,
                'payment_ref' => $request->paymentReference,
                'state' => 'requested',
                'version' => 1,
                'min_required_seq' => 0,
                'invoice_ref' => null,
                'execution_id' => null,
                'external_payment_ref' => null,
                'confirmation_url' => null,
                'replay_payload' => $replay,
            ],
            [
                'event_type' => 'billing.acquisition.requested',
                'acquisition_id' => $acquisitionId,
                'seller_ref' => $sellerRef,
                'authority_epoch' => $authorityEpoch,
                'acquisition_kind' => self::KIND_ACQUIRING,
                'shadow_only' => $shadowOnly,
                'order_ref' => $request->orderRef,
                'payment_ref' => $request->paymentReference,
                'amount_minor' => $request->amountMinor,
                'currency' => $request->currency,
            ],
        );

        $acquisitionId = (string) $saga['acquisition_id'];
        $version = (int) ($saga['version'] ?? 1);
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
        $invoiceRef = is_string($saga['invoice_ref'] ?? null) ? $saga['invoice_ref'] : self::invoiceRefFor($request->paymentReference);
        $storedReplay = self::decodeReplayPayload($saga['replay_payload'] ?? $replay);
        if ($storedReplay === []) {
            $storedReplay = $replay;
        }

        $this->assertOutsideDbTransaction();

        // Step 1: Atomic composite recordObligation + createInvoice + issueInvoice in Rust.
        try {
            $invoiceResp = $this->receivables->issueInvoiceForObligation(
                $sellerRef,
                $authorityEpoch,
                self::commandKey($acquisitionId, self::STEP_INVOICE),
                $acquisitionId,
                self::buildIssueInvoiceForObligationInput($storedReplay),
            );
            $minSeq = max($minSeq, self::extractJournalSeq($invoiceResp));
            $invoiceRef = self::extractInvoiceRef($invoiceResp) ?? $invoiceRef;
            $saga = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                'state' => 'invoiced',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
            ]);
            $version = (int) ($saga['version'] ?? ($version + 1));
            $minSeq = max($minSeq, (int) ($saga['min_required_seq'] ?? 0));
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException $e) {
            return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
        }

        // Step 2: Declare settlement intent in Rust.
        try {
            $intentResp = $this->receivables->declareSettlementIntent(
                $sellerRef,
                $authorityEpoch,
                self::commandKey($acquisitionId, self::STEP_INTENT),
                $acquisitionId,
                self::buildDeclareSettlementIntentInput($storedReplay),
            );
            $minSeq = max($minSeq, self::extractJournalSeq($intentResp));
            $saga = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                'state' => 'intent_declared',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
            ]);
            $version = (int) ($saga['version'] ?? ($version + 1));
            $minSeq = max($minSeq, (int) ($saga['min_required_seq'] ?? 0));
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException $e) {
            return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
        }

        // Step 3: Admit payment execution in Rust (enqueues pull-mode Host SPI task `dispatch_payment`).
        try {
            $admitResp = $this->execution->admitPaymentExecution(
                $sellerRef,
                $authorityEpoch,
                self::commandKey($acquisitionId, self::STEP_ADMIT),
                $acquisitionId,
                self::buildAdmitPaymentExecutionInput($storedReplay, $invoiceRef),
            );
            $minSeq = max($minSeq, self::extractJournalSeq($admitResp));
            $resolvedExecutionId = self::extractExecutionId($admitResp) ?? $executionId;
            $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                'state' => 'admitted',
                'invoice_ref' => $invoiceRef,
                'execution_id' => $resolvedExecutionId,
                'min_required_seq' => $minSeq,
            ]);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException $e) {
            return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
        }

        // Step 4 runs asynchronously in PullHostSpiWorker outside PHP-FPM.
        return new CheckoutPaymentStatus(
            status: 'pending',
            billiumOperationRef: $request->paymentReference,
            currency: $request->currency,
            confirmationUrl: null,
        );
    }

    public function findPaymentByReference(string $reference): ?CheckoutPaymentStatus
    {
        // Strictly resolve the authenticated seller BEFORE any DB or Rust lookup (B2).
        $scope = $this->resolveScope($reference);
        $sellerRef = $scope['seller_ref'];
        $authorityEpoch = $scope['authority_epoch'];

        $saga = $this->loadSaga($sellerRef, $reference);
        $acquisitionId = $saga !== null
            ? (string) $saga['acquisition_id']
            : self::acquisitionIdFor($sellerRef, $reference);

        $projection = $this->loadPaymentProjection($sellerRef, $reference);
        $cursorSeq = $this->loadProjectionCursor($sellerRef);
        $minRequiredSeq = (int) ($saga['min_required_seq'] ?? 0);

        $replay = $saga !== null ? self::decodeReplayPayload($saga['replay_payload'] ?? []) : [];
        $currency = (string) ($projection['currency'] ?? $replay['currency'] ?? 'RUB');

        // S03 §3.2 barrier: positive confirmation from local projection requires applied_seq >= min_required_seq
        // and no open discrepancy.
        if ($projection !== null
            && !$projection['has_open_discrepancy']
            && $cursorSeq >= max($minRequiredSeq, (int) $projection['source_seq'])
        ) {
            $projState = (string) ($projection['execution_state'] ?? $projection['observed_state'] ?? '');
            if (in_array($projState, ['succeeded', 'captured'], true)) {
                return new CheckoutPaymentStatus(
                    status: 'captured',
                    billiumOperationRef: $reference,
                    currency: $currency,
                    capturedMinor: (int) $projection['captured_minor'],
                    confirmationUrl: null,
                );
            }
            if (in_array($projState, ['failed', 'failed-terminal'], true)) {
                return new CheckoutPaymentStatus(
                    status: 'failed',
                    billiumOperationRef: $reference,
                    currency: $currency,
                    confirmationUrl: null,
                );
            }
            if (in_array($projState, ['canceled', 'cancelled'], true)) {
                return new CheckoutPaymentStatus(
                    status: 'cancelled',
                    billiumOperationRef: $reference,
                    currency: $currency,
                    confirmationUrl: null,
                );
            }
        }

        if ($saga !== null) {
            $sagaState = (string) $saga['state'];
            $confirmationUrl = is_string($saga['confirmation_url'] ?? null) && $saga['confirmation_url'] !== ''
                ? $saga['confirmation_url']
                : null;

            if ($sagaState === 'succeeded') {
                $capturedMinor = isset($projection['captured_minor'])
                    ? (int) $projection['captured_minor']
                    : (isset($replay['amount_minor']) ? (int) $replay['amount_minor'] : null);

                return new CheckoutPaymentStatus(
                    status: 'captured',
                    billiumOperationRef: $reference,
                    currency: $currency,
                    capturedMinor: $capturedMinor,
                    confirmationUrl: null,
                );
            }
            if ($sagaState === 'failed') {
                return new CheckoutPaymentStatus('failed', $reference, $currency);
            }
            if ($sagaState === 'compensated') {
                return new CheckoutPaymentStatus('cancelled', $reference, $currency);
            }
        }

        // Query supported EnvelopeV2 `/receipts/find-command` endpoint (never unregistered `/queries`, M8).
        $admitReceipt = $this->recovery->findCommandReceipt(
            $sellerRef,
            self::commandKey($acquisitionId, self::STEP_ADMIT),
            $authorityEpoch,
        );
        $invoiceReceipt = $this->recovery->findCommandReceipt(
            $sellerRef,
            self::commandKey($acquisitionId, self::STEP_INVOICE),
            $authorityEpoch,
        );
        $causationReceipts = $this->recovery->listByCausation($sellerRef, $acquisitionId, $authorityEpoch);

        $liveOutcome = $this->extractPaymentOutcomeFromReceipts(
            array_values(array_filter([$admitReceipt, $invoiceReceipt, ...$causationReceipts], 'is_array')),
        );

        // Authoritative absence: neither local saga nor Rust receipts exist for this seller+reference.
        if ($saga === null && $admitReceipt === null && $invoiceReceipt === null && $causationReceipts === []) {
            return null;
        }

        $confirmationUrl = $saga !== null && is_string($saga['confirmation_url'] ?? null) && $saga['confirmation_url'] !== ''
            ? $saga['confirmation_url']
            : ($liveOutcome['confirmation_url'] ?? null);

        $mapped = $liveOutcome['status'] ?? 'pending';
        if (in_array($mapped, ['captured', 'failed', 'cancelled'], true)) {
            $confirmationUrl = null;
        }

        return new CheckoutPaymentStatus(
            status: $mapped === 'pending' && $confirmationUrl !== null ? 'requires_action' : $mapped,
            billiumOperationRef: $reference,
            currency: $liveOutcome['currency'] ?? $currency,
            capturedMinor: $liveOutcome['captured_minor'] ?? null,
            confirmationUrl: $confirmationUrl,
        );
    }

    public function initiateRefund(CheckoutRefundRequest $request): CheckoutRefundStatus
    {
        // Strictly resolve the authenticated seller BEFORE any lookup or admission (B2).
        $scope = $this->resolveScope($request);
        $sellerRef = $scope['seller_ref'];
        $authorityEpoch = $scope['authority_epoch'];
        $shadowOnly = $this->isShadowOnly();

        $this->verifyRefundFreeze($request, $sellerRef);

        $originalSaga = $this->loadSaga($sellerRef, $request->paymentReference);
        if ($originalSaga === null) {
            throw new DomainException('Original payment is unavailable for the authenticated seller.');
        }
        if ((string) $originalSaga['seller_ref'] !== $sellerRef) {
            throw new DomainException('Original payment belongs to a different seller.');
        }

        $refundAcquisitionId = self::acquisitionIdFor($sellerRef, $request->refundReference);
        $executionId = 'exec:refund:'.$refundAcquisitionId.':'.$request->refundReference;
        $replay = [
            'acquisition_id' => $refundAcquisitionId,
            'acquisition_kind' => self::KIND_REFUND,
            'seller_ref' => $sellerRef,
            'authority_epoch' => $authorityEpoch,
            'order_ref' => (string) ($originalSaga['order_ref'] ?? ''),
            'payment_ref' => $request->refundReference,
            'original_payment_ref' => $request->paymentReference,
            'execution_id' => $executionId,
            'provider' => $this->config->defaultProvider,
            'amount_minor' => $request->amountMinor,
            'currency' => $request->currency,
            'reason' => $request->reason,
            'requested_at' => $request->requestedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'shadow_only' => $shadowOnly,
        ];

        // Step 0: Commit local refund saga + mandatory outbox (without persisting raw freezeToken in Rust payload).
        $saga = $this->persistStep0(
            [
                'acquisition_id' => $refundAcquisitionId,
                'seller_ref' => $sellerRef,
                'authority_epoch' => $authorityEpoch,
                'acquisition_kind' => self::KIND_REFUND,
                'shadow_only' => $shadowOnly,
                'order_ref' => (string) ($originalSaga['order_ref'] ?? ''),
                'payment_ref' => $request->refundReference,
                'state' => 'requested',
                'version' => 1,
                'min_required_seq' => 0,
                'invoice_ref' => is_string($originalSaga['invoice_ref'] ?? null) ? $originalSaga['invoice_ref'] : null,
                'execution_id' => null,
                'external_payment_ref' => null,
                'confirmation_url' => null,
                'replay_payload' => $replay,
            ],
            [
                'event_type' => 'billing.refund.requested',
                'acquisition_id' => $refundAcquisitionId,
                'seller_ref' => $sellerRef,
                'authority_epoch' => $authorityEpoch,
                'refund_ref' => $request->refundReference,
                'original_payment_ref' => $request->paymentReference,
                'amount_minor' => $request->amountMinor,
                'currency' => $request->currency,
                'shadow_only' => $shadowOnly,
            ],
        );

        $version = (int) ($saga['version'] ?? 1);
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
        $storedReplay = self::decodeReplayPayload($saga['replay_payload'] ?? $replay);
        if ($storedReplay === []) {
            $storedReplay = $replay;
        }

        $this->assertOutsideDbTransaction();

        $commandKey = self::commandKey($refundAcquisitionId, self::STEP_REFUND_ADMIT);
        try {
            $resp = $this->execution->admitPaymentExecution(
                $sellerRef,
                $authorityEpoch,
                $commandKey,
                $refundAcquisitionId,
                self::buildAdmitPaymentExecutionInput($storedReplay),
            );
            $minSeq = max($minSeq, self::extractJournalSeq($resp));
            $resolvedExec = self::extractExecutionId($resp) ?? $executionId;
            $this->persistCasUpdate($refundAcquisitionId, $sellerRef, $version, [
                'state' => 'admitted',
                'execution_id' => $resolvedExec,
                'min_required_seq' => $minSeq,
            ]);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException) {
            $this->persistCasUpdate($refundAcquisitionId, $sellerRef, $version, [
                'state' => 'unknown',
                'min_required_seq' => $minSeq,
            ]);
        }

        return new CheckoutRefundStatus('pending', $request->refundReference);
    }

    public function findRefundByReference(string $reference): ?CheckoutRefundStatus
    {
        $scope = $this->resolveScope($reference);
        $sellerRef = $scope['seller_ref'];
        $authorityEpoch = $scope['authority_epoch'];

        $saga = $this->loadSaga($sellerRef, $reference);
        if ($saga !== null && (string) ($saga['acquisition_kind'] ?? '') !== self::KIND_REFUND) {
            return null;
        }
        $refundAcquisitionId = $saga !== null
            ? (string) $saga['acquisition_id']
            : self::acquisitionIdFor($sellerRef, $reference);

        if ($saga !== null) {
            $state = (string) $saga['state'];
            if ($state === 'succeeded') {
                return new CheckoutRefundStatus('succeeded', $reference);
            }
            if ($state === 'failed' || $state === 'compensated') {
                return new CheckoutRefundStatus('failed', $reference);
            }
        }

        $projection = $this->loadPaymentProjection($sellerRef, $reference);
        $cursorSeq = $this->loadProjectionCursor($sellerRef);
        $minRequiredSeq = (int) ($saga['min_required_seq'] ?? 0);
        if ($projection !== null
            && !$projection['has_open_discrepancy']
            && $cursorSeq >= max($minRequiredSeq, (int) $projection['source_seq'])
        ) {
            $projState = (string) ($projection['execution_state'] ?? $projection['observed_state'] ?? '');
            if (in_array($projState, ['succeeded', 'captured'], true)) {
                return new CheckoutRefundStatus('succeeded', $reference);
            }
            if (in_array($projState, ['failed', 'failed-terminal', 'canceled', 'cancelled'], true)) {
                return new CheckoutRefundStatus('failed', $reference);
            }
        }

        // Supported EnvelopeV2 `/receipts/find-command` lookup (never unregistered `/queries`, M8).
        $receipt = $this->recovery->findCommandReceipt(
            $sellerRef,
            self::commandKey($refundAcquisitionId, self::STEP_REFUND_ADMIT),
            $authorityEpoch,
        );
        $causation = $this->recovery->listByCausation($sellerRef, $refundAcquisitionId, $authorityEpoch);

        if ($saga === null && $receipt === null && $causation === []) {
            return null;
        }

        $outcome = $this->extractPaymentOutcomeFromReceipts(
            array_values(array_filter([$receipt, ...$causation], 'is_array')),
        );
        $mapped = match ($outcome['status'] ?? 'pending') {
            'captured' => 'succeeded',
            'failed', 'cancelled' => 'failed',
            default => 'pending',
        };

        return new CheckoutRefundStatus($mapped, $reference);
    }

    public function issueB2bInvoice(CheckoutPaymentRequest $request): CheckoutPaymentStatus
    {
        $this->assertValidLines($request);
        $scope = $this->resolveScope($request);
        $sellerRef = $scope['seller_ref'];
        $authorityEpoch = $scope['authority_epoch'];
        $billingAccountRef = $scope['billing_account_ref'] ?? ($request->customerRef ?? 'account:'.$request->paymentReference);
        $shadowOnly = $this->isShadowOnly();

        $acquisitionId = self::acquisitionIdFor($sellerRef, $request->paymentReference);
        $replay = $this->buildCheckoutReplayPayload(
            request: $request,
            acquisitionId: $acquisitionId,
            sellerRef: $sellerRef,
            authorityEpoch: $authorityEpoch,
            billingAccountRef: $billingAccountRef,
            acquisitionKind: self::KIND_B2B_INVOICE,
            executionId: null,
            shadowOnly: $shadowOnly,
            documentProfile: 'ru_b2b_school',
            closingAct: true,
        );

        $saga = $this->persistStep0(
            [
                'acquisition_id' => $acquisitionId,
                'seller_ref' => $sellerRef,
                'authority_epoch' => $authorityEpoch,
                'acquisition_kind' => self::KIND_B2B_INVOICE,
                'shadow_only' => $shadowOnly,
                'order_ref' => $request->orderRef,
                'payment_ref' => $request->paymentReference,
                'state' => 'requested',
                'version' => 1,
                'min_required_seq' => 0,
                'invoice_ref' => null,
                'execution_id' => null,
                'external_payment_ref' => null,
                'confirmation_url' => null,
                'replay_payload' => $replay,
            ],
            [
                'event_type' => 'billing.b2b_invoice.requested',
                'acquisition_id' => $acquisitionId,
                'seller_ref' => $sellerRef,
                'authority_epoch' => $authorityEpoch,
                'acquisition_kind' => self::KIND_B2B_INVOICE,
                'shadow_only' => $shadowOnly,
                'order_ref' => $request->orderRef,
                'payment_ref' => $request->paymentReference,
                'amount_minor' => $request->amountMinor,
                'currency' => $request->currency,
            ],
        );

        $acquisitionId = (string) $saga['acquisition_id'];
        $version = (int) ($saga['version'] ?? 1);
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
        $invoiceRef = is_string($saga['invoice_ref'] ?? null) ? $saga['invoice_ref'] : self::invoiceRefFor($request->paymentReference);
        $storedReplay = self::decodeReplayPayload($saga['replay_payload'] ?? $replay);
        if ($storedReplay === []) {
            $storedReplay = $replay;
        }

        $this->assertOutsideDbTransaction();

        try {
            $resp = $this->receivables->issueInvoiceForObligation(
                $sellerRef,
                $authorityEpoch,
                self::commandKey($acquisitionId, self::STEP_INVOICE),
                $acquisitionId,
                self::buildIssueInvoiceForObligationInput($storedReplay),
            );
            $minSeq = max($minSeq, self::extractJournalSeq($resp));
            $invoiceRef = self::extractInvoiceRef($resp) ?? $invoiceRef;
            $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                'state' => 'invoiced',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
            ]);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException $e) {
            return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
        }

        // Document PDF rendering runs asynchronously in PullHostSpiWorker (`render_document`).
        return new CheckoutPaymentStatus('pending', $invoiceRef, $request->currency);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCheckoutReplayPayload(
        CheckoutPaymentRequest $request,
        string $acquisitionId,
        string $sellerRef,
        int $authorityEpoch,
        string $billingAccountRef,
        string $acquisitionKind,
        ?string $executionId,
        bool $shadowOnly,
        string $documentProfile,
        bool $closingAct,
    ): array {
        $obligationRef = self::obligationRefFor($request->paymentReference);
        $invoiceRef = self::invoiceRefFor($request->paymentReference);
        $intentRef = self::intentRefFor($request->paymentReference);
        $customerRef = $request->customerRef ?? 'customer:'.$request->paymentReference;
        $primaryComponent = (string) ($request->lines[0]['component'] ?? 'checkout.order');
        $placedAtUtc = $request->placedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        $termsDigest = 'sha256:'.hash('sha256', json_encode([
            'orderRef' => $request->orderRef,
            'paymentRef' => $request->paymentReference,
            'currency' => $request->currency,
            'amountMinor' => $request->amountMinor,
            'taxMinor' => $request->taxMinor,
            'lines' => $request->lines,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return [
            'acquisition_id' => $acquisitionId,
            'acquisition_kind' => $acquisitionKind,
            'seller_ref' => $sellerRef,
            'authority_epoch' => $authorityEpoch,
            'billing_account_ref' => $billingAccountRef,
            'customer_ref' => $customerRef,
            'customer_email' => $request->customerEmail,
            'order_ref' => $request->orderRef,
            'order_number' => $request->orderNumber,
            'payment_ref' => $request->paymentReference,
            'obligation_ref' => $obligationRef,
            'invoice_ref' => $invoiceRef,
            'intent_ref' => $intentRef,
            'execution_id' => $executionId,
            'provider' => $this->config->defaultProvider,
            'component_ref' => $primaryComponent,
            'currency' => $request->currency,
            'amount_minor' => $request->amountMinor,
            'tax_minor' => $request->taxMinor,
            'terms_digest' => $termsDigest,
            'placed_at' => $placedAtUtc,
            'document_profile' => $documentProfile,
            'closing_act' => $closingAct,
            'shadow_only' => $shadowOnly,
            'lines' => array_values($request->lines),
        ];
    }

    private function isShadowOnly(): bool
    {
        return $this->config->shadowOnly || $this->config->engine === EdufyBilliumRustConfig::ENGINE_RUST_SHADOW;
    }

    /** @return array{seller_ref: string, authority_epoch: int, billing_account_ref?: string} */
    private function resolveScope(CheckoutPaymentRequest|CheckoutRefundRequest|string|null $context): array
    {
        if ($this->sellerResolver !== null) {
            $resolved = ($this->sellerResolver)($context);
            $sellerRef = (string) ($resolved['seller_ref'] ?? '');
            $epoch = (int) ($resolved['authority_epoch'] ?? 0);
            if ($sellerRef === '' || $epoch < 1) {
                throw new LogicException('Resolved Billium-Rust scope requires non-empty seller_ref and authority_epoch >= 1.');
            }

            return $resolved;
        }

        $sellerRef = $this->config->defaultSellerRef;
        if ($this->tenant !== null) {
            $state = $this->tenant->current();
            if ($state->kind === 'active') {
                $ns = $state->context->identity->namespace;
                $id = $state->context->identity->id;
                if (!in_array($ns, ['school', 'ministry'], true)) {
                    throw new LogicException("Unsupported Billium-Rust seller namespace '{$ns}'.");
                }
                $sellerRef = 'seller:'.$ns.':'.$id;
            }
        }

        return [
            'seller_ref' => $sellerRef,
            'authority_epoch' => $this->config->authorityEpochFor($sellerRef),
        ];
    }

    private function assertValidLines(CheckoutPaymentRequest $request): void
    {
        $lines = $request->lines;
        if ($lines === []
            || $request->amountMinor <= 0
            || $request->taxMinor < 0
            || $request->taxMinor > $request->amountMinor
            || array_sum(array_column($lines, 'total')) !== $request->amountMinor
            || array_sum(array_column($lines, 'tax')) !== $request->taxMinor) {
            throw new DomainException('Invoice lines must cover the exact checkout payment and its tax.');
        }
    }

    private function assertOutsideDbTransaction(): void
    {
        if ($this->commitStep0 !== null) {
            return;
        }
        if ($this->db !== null) {
            if ($this->db->transactionLevel() !== 0) {
                throw new LogicException('Billium-Rust HTTP commands require Tx0 (Step 0 must commit first).');
            }

            return;
        }
        foreach (DB::getConnections() as $connection) {
            if ($connection->transactionLevel() !== 0) {
                throw new LogicException('Billium-Rust HTTP commands require Tx0 (Step 0 must commit first).');
            }
        }
    }

    private function verifyRefundFreeze(CheckoutRefundRequest $request, string $sellerRef): void
    {
        if ($this->refundFreezeVerifier !== null) {
            ($this->refundFreezeVerifier)($request, $sellerRef);

            return;
        }

        if ($request->freezeToken === '') {
            throw new DomainException('Refund authorization freeze token is required.');
        }

        $db = $this->connection();
        $spaceId = function_exists('config') && function_exists('app') && app()->bound('config')
            ? config('tariffler.space_id')
            : null;
        $query = $db->table('trf_grant_freezes')
            ->where('id', $request->freezeToken)
            ->where('state', 'frozen')
            ->where('reason', 'checkout_refund');
        if ($spaceId !== null && $spaceId !== '') {
            $query->where('space_id', $spaceId);
        }
        $freeze = $query->first();
        if ($freeze === null) {
            throw new DomainException('Refund authorization is no longer active.');
        }
        $expectedEvidence = 'edufy:refund:'.$request->refundReference;
        $actualEvidence = (string) ($freeze->evidence_ref ?? '');
        if ($actualEvidence !== $expectedEvidence && !str_ends_with($actualEvidence, ':refund:'.$request->refundReference)) {
            throw new DomainException('Refund freeze evidence does not match refund reference.');
        }
    }

    /**
     * @param array<string, mixed> $sagaRow
     * @param array<string, mixed> $outboxEvent
     * @return array<string, mixed>
     */
    private function persistStep0(array $sagaRow, array $outboxEvent): array
    {
        if ($this->commitStep0 !== null) {
            $existing = ($this->commitStep0)($sagaRow, $outboxEvent);
            $this->assertExistingSagaMatches($existing, $sagaRow);

            return $existing;
        }

        $db = $this->connection();
        $table = $this->acquisitionsTable($db);
        $now = $this->nowTimestamp();

        return $db->transaction(function () use ($db, $table, $sagaRow, $outboxEvent, $now): array {
            $existing = $db->table($table)
                ->where('seller_ref', $sagaRow['seller_ref'])
                ->where('payment_ref', $sagaRow['payment_ref'])
                ->first();
            if ($existing !== null) {
                $existingArr = (array) $existing;
                $this->assertExistingSagaMatches($existingArr, $sagaRow);

                return $existingArr;
            }

            $encodedReplay = json_encode($sagaRow['replay_payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $db->table($table)->insert([
                'acquisition_id' => $sagaRow['acquisition_id'],
                'seller_ref' => $sagaRow['seller_ref'],
                'authority_epoch' => $sagaRow['authority_epoch'],
                'acquisition_kind' => $sagaRow['acquisition_kind'],
                'shadow_only' => $sagaRow['shadow_only'] ? 1 : 0,
                'order_ref' => $sagaRow['order_ref'],
                'payment_ref' => $sagaRow['payment_ref'],
                'state' => 'requested',
                'version' => 1,
                'min_required_seq' => 0,
                'invoice_ref' => $sagaRow['invoice_ref'],
                'execution_id' => $sagaRow['execution_id'],
                'external_payment_ref' => null,
                'confirmation_url' => null,
                'replay_payload' => $encodedReplay,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // Mandatory atomic outbox insertion (M1): NEVER silently skip if carrier_outbox is missing!
            $outboxRow = [
                'id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy:bil_outbox:'.$sagaRow['acquisition_id'].':'.$outboxEvent['event_type'])->toString(),
                'name' => $outboxEvent['event_type'],
                'schema_version' => 1,
                'owner_module' => 'Billing',
                'actor_type' => 'system',
                'actor_id' => null,
                'payload' => json_encode($outboxEvent, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'occurred_at' => $now,
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($db->getSchemaBuilder()->hasColumn('carrier_outbox', 'origin_scope_type')) {
                [$scopeType, $scopeId] = self::originScopeFromSeller((string) $sagaRow['seller_ref']);
                $outboxRow['origin_scope_type'] = $scopeType;
                $outboxRow['origin_scope_id'] = $scopeId;
            }
            $db->table('carrier_outbox')->insert($outboxRow);

            return $sagaRow;
        });
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $expected
     */
    private function assertExistingSagaMatches(array $existing, array $expected): void
    {
        if ((string) ($existing['seller_ref'] ?? '') !== (string) $expected['seller_ref']) {
            throw new DomainException('Acquisition seller_ref mismatch for existing payment reference.');
        }
        if ((string) ($existing['acquisition_id'] ?? '') !== (string) $expected['acquisition_id']) {
            throw new DomainException('Acquisition identity mismatch for existing payment reference.');
        }
        if (isset($existing['acquisition_kind']) && (string) $existing['acquisition_kind'] !== (string) $expected['acquisition_kind']) {
            throw new DomainException('Acquisition kind mismatch for existing payment reference.');
        }
        if ((int) ($existing['authority_epoch'] ?? 0) !== (int) $expected['authority_epoch']) {
            throw new DomainException('Acquisition authority_epoch mismatch for existing payment reference.');
        }
        if (array_key_exists('shadow_only', $existing) && (bool) $existing['shadow_only'] !== (bool) $expected['shadow_only']) {
            throw new DomainException('Acquisition shadow_only isolation mismatch for existing payment reference.');
        }
    }

    /**
     * Seller-scoped CAS update with monotonic `min_required_seq` (M2).
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function persistCasUpdate(
        string $acquisitionId,
        string $sellerRef,
        int $expectedVersion,
        array $fields,
    ): array {
        $targetState = (string) ($fields['state'] ?? '');
        $allowedFrom = self::ALLOWED_TRANSITIONS[$targetState] ?? throw new LogicException("Unsupported saga target state '{$targetState}'.");

        if ($this->updateSaga !== null) {
            $updated = ($this->updateSaga)($acquisitionId, $sellerRef, $expectedVersion, $fields, $allowedFrom);

            return $updated ?? ($fields + [
                'acquisition_id' => $acquisitionId,
                'seller_ref' => $sellerRef,
                'version' => $expectedVersion + 1,
            ]);
        }

        $db = $this->connection();
        $table = $this->acquisitionsTable($db);
        $maxFn = $this->monotonicMaxFunction($db);
        $minSeq = max(0, (int) ($fields['min_required_seq'] ?? 0));
        $now = $this->nowTimestamp();

        $setClauses = [
            'state = ?',
            "min_required_seq = {$maxFn}(min_required_seq, ?)",
            'version = version + 1',
            'updated_at = ?',
        ];
        $bindings = [$targetState, $minSeq, $now];

        foreach (['invoice_ref', 'execution_id', 'external_payment_ref', 'confirmation_url'] as $col) {
            if (array_key_exists($col, $fields) && $fields[$col] !== null) {
                $setClauses[] = "{$col} = ?";
                $bindings[] = $fields[$col];
            }
        }

        $placeholders = implode(', ', array_fill(0, count($allowedFrom), '?'));
        $sql = sprintf(
            'UPDATE %s SET %s WHERE acquisition_id = ? AND seller_ref = ? AND version = ? AND state IN (%s)',
            $table,
            implode(', ', $setClauses),
            $placeholders,
        );
        $bindings = array_merge($bindings, [$acquisitionId, $sellerRef, $expectedVersion], $allowedFrom);

        $affected = $db->affectingStatement($sql, $bindings);

        $reloaded = $db->table($table)
            ->where('acquisition_id', $acquisitionId)
            ->where('seller_ref', $sellerRef)
            ->first();
        if ($reloaded !== null) {
            return (array) $reloaded;
        }
        if ($affected === 0) {
            throw new DomainException("Acquisition saga {$acquisitionId} not found for seller {$sellerRef}.");
        }

        return $fields + [
            'acquisition_id' => $acquisitionId,
            'seller_ref' => $sellerRef,
            'version' => $expectedVersion + 1,
        ];
    }

    /** @return array<string, mixed>|null */
    private function loadSaga(string $sellerRef, string $paymentReference): ?array
    {
        if ($this->findSaga !== null) {
            $row = ($this->findSaga)($sellerRef, $paymentReference);
            if ($row !== null && (string) ($row['seller_ref'] ?? '') !== $sellerRef) {
                throw new DomainException('Cross-seller saga row rejected.');
            }

            return $row;
        }

        $db = $this->connection();
        $row = $db->table($this->acquisitionsTable($db))
            ->where('seller_ref', $sellerRef)
            ->where('payment_ref', $paymentReference)
            ->first();

        return $row === null ? null : (array) $row;
    }

    /** @return array<string, mixed>|null */
    private function loadPaymentProjection(string $sellerRef, string $operationRef): ?array
    {
        if ($this->findSaga !== null && $this->db === null) {
            return null;
        }

        $db = $this->connection();
        $table = $this->reconcileProjectionTable($db);
        if (!$this->tableExists($db, $table)) {
            return null;
        }

        $row = $db->table($table)
            ->where('seller_ref', $sellerRef)
            ->where('operation_ref', $operationRef)
            ->orderByDesc('source_seq')
            ->first();
        if ($row === null) {
            return null;
        }
        $arr = (array) $row;
        $arr['has_open_discrepancy'] = (bool) ($arr['has_open_discrepancy'] ?? false);

        return $arr;
    }

    private function loadProjectionCursor(string $sellerRef): int
    {
        if ($this->findSaga !== null && $this->db === null) {
            return 0;
        }

        $db = $this->connection();
        $table = $this->cursorTable($db);
        if (!$this->tableExists($db, $table)) {
            return 0;
        }

        $row = $db->table($table)->where('seller_ref', $sellerRef)->first();

        return $row !== null ? (int) ($row->applied_seq ?? 0) : 0;
    }

    /**
     * @param list<array<string, mixed>> $receipts
     * @return array{status?: string, currency?: string, captured_minor?: ?int, confirmation_url?: ?string}
     */
    private function extractPaymentOutcomeFromReceipts(array $receipts): array
    {
        $result = [];
        foreach ($receipts as $receipt) {
            $rawStatus = $receipt['status']
                ?? $receipt['provider_status']
                ?? $receipt['receipt']['status']
                ?? $receipt['receipt']['provider_status']
                ?? null;
            if (is_string($rawStatus) && $rawStatus !== '') {
                $mapped = match ($rawStatus) {
                    'succeeded', 'captured' => 'captured',
                    'failed', 'failed-terminal' => 'failed',
                    'canceled', 'cancelled' => 'cancelled',
                    'pending', 'admitted', 'dispatched', 'issued', 'unknown', 'accepted-unknown' => 'pending',
                    default => throw new DomainException("Unrecognized Billium-Rust payment status '{$rawStatus}'."),
                };
                // Terminal statuses supersede pending statuses when scanning multiple causation receipts.
                if (!isset($result['status']) || $result['status'] === 'pending') {
                    $result['status'] = $mapped;
                }
            }
            $currency = $receipt['currency'] ?? $receipt['receipt']['currency'] ?? null;
            if (is_string($currency) && $currency !== '') {
                $result['currency'] = $currency;
            }
            $captured = $receipt['captured_minor'] ?? $receipt['receipt']['captured_minor'] ?? null;
            if (is_numeric($captured)) {
                $result['captured_minor'] = (int) $captured;
            }
            $url = $receipt['confirmation_url'] ?? $receipt['receipt']['confirmation_url'] ?? null;
            if (is_string($url) && $url !== '') {
                $result['confirmation_url'] = $url;
            }
        }

        return $result;
    }

    private function markUnknown(
        string $acquisitionId,
        string $sellerRef,
        int $expectedVersion,
        CheckoutPaymentRequest $request,
        int $minSeq,
        ?string $invoiceRef,
        ?string $executionId,
        Throwable $cause,
    ): CheckoutPaymentStatus {
        // Any timeout, network failure, or ambiguous error on steps 1–3 MUST set state='unknown' (NEVER 'failed'!).
        // CAS protects already-admitted/terminal sagas from being overwritten by a late competing timeout (M2).
        $fields = [
            'state' => 'unknown',
            'min_required_seq' => $minSeq,
        ];
        if ($invoiceRef !== null) {
            $fields['invoice_ref'] = $invoiceRef;
        }
        if ($executionId !== null) {
            $fields['execution_id'] = $executionId;
        }
        $this->persistCasUpdate($acquisitionId, $sellerRef, $expectedVersion, $fields);

        return new CheckoutPaymentStatus(
            status: 'pending',
            billiumOperationRef: $request->paymentReference,
            currency: $request->currency,
            confirmationUrl: null,
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db ?? DB::connection($this->config->connection);
    }

    private function acquisitionsTable(ConnectionInterface $db): string
    {
        return $this->isSqlite($db) ? 'bil_acquisitions' : 'commerce.bil_acquisitions';
    }

    private function reconcileProjectionTable(ConnectionInterface $db): string
    {
        return $this->isSqlite($db) ? 'bil_payment_reconcile_projections' : 'commerce.bil_payment_reconcile_projections';
    }

    private function cursorTable(ConnectionInterface $db): string
    {
        return $this->isSqlite($db) ? 'bil_projection_cursors' : 'commerce.bil_projection_cursors';
    }

    private function isSqlite(ConnectionInterface $db): bool
    {
        return method_exists($db, 'getDriverName') && $db->getDriverName() === 'sqlite';
    }

    private function monotonicMaxFunction(ConnectionInterface $db): string
    {
        return $this->isSqlite($db) ? 'MAX' : 'GREATEST';
    }

    private function tableExists(ConnectionInterface $db, string $table): bool
    {
        try {
            $plain = str_contains($table, '.') ? explode('.', $table, 2)[1] : $table;

            return $db->getSchemaBuilder()->hasTable($table) || $db->getSchemaBuilder()->hasTable($plain);
        } catch (Throwable) {
            return false;
        }
    }

    private function nowTimestamp(): string
    {
        return (new \DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
    }

    /** @return array{0: string, 1: ?string} */
    private static function originScopeFromSeller(string $sellerRef): array
    {
        if (preg_match('/\Aseller:(school|ministry):(.+)\z/', $sellerRef, $m) === 1) {
            return [$m[1], $m[2]];
        }

        return ['platform', null];
    }

    /**
     * @param mixed $raw
     * @return array<string, mixed>
     */
    public static function decodeReplayPayload(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /** @param array<string, mixed> $response */
    public static function extractJournalSeq(array $response): int
    {
        $seq = $response['journal_seq'] ?? $response['receipt']['journal_seq'] ?? 0;

        return is_numeric($seq) ? max(0, (int) $seq) : 0;
    }

    /** @param array<string, mixed> $response */
    public static function extractInvoiceRef(array $response): ?string
    {
        $ref = $response['invoice_ref']
            ?? $response['receipt']['invoice_ref']
            ?? $response['receipt']['invoiceRef']
            ?? $response['receipt']['legal_document_ref']
            ?? $response['receipt']['legalDocumentRef']
            ?? null;

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    /** @param array<string, mixed> $response */
    public static function extractExecutionId(array $response): ?string
    {
        $id = $response['execution_id']
            ?? $response['receipt']['execution_id']
            ?? $response['receipt']['executionId']
            ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @param array<string, mixed> $source */
    private static function requireNonEmptyString(array $source, string $key): string
    {
        $value = $source[$key] ?? null;
        if (!is_string($value) || trim($value) === '' || str_contains($value, "\0")) {
            throw new DomainException("Missing or invalid required string field '{$key}'.");
        }

        return $value;
    }

    /** @param array<string, mixed> $source */
    private static function requirePositiveInt(array $source, string $key): int
    {
        $value = $source[$key] ?? null;
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new DomainException("Missing or invalid required integer field '{$key}'.");
        }
        $int = (int) $value;
        if ($int <= 0) {
            throw new DomainException("Field '{$key}' must be strictly positive.");
        }

        return $int;
    }

    /** @param array<string, mixed> $source */
    private static function requireNonNegativeInt(array $source, string $key): int
    {
        $value = $source[$key] ?? null;
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new DomainException("Missing or invalid required integer field '{$key}'.");
        }
        $int = (int) $value;
        if ($int < 0) {
            throw new DomainException("Field '{$key}' must be non-negative.");
        }

        return $int;
    }
}
