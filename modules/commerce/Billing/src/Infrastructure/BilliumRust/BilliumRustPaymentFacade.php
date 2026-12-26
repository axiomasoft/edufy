<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Contracts\Fulfillment\RefundFinalizeRequest;
use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Payments\CheckoutPaymentStatus;
use Billing\Contracts\Payments\CheckoutRefundRequest;
use Billing\Contracts\Payments\CheckoutRefundStatus;
use Billing\Contracts\Segments\CanonicalRef;
use Billing\Domain\Tax\RussianTaxCalculator;
use Billing\Domain\Tax\TaxComputationInput;
use Billing\Domain\Tax\TaxPolicyVersion;
use Billium\Laravel\EventFeedClient;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ProblemException;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Ramsey\Uuid\Uuid;
use Tariffler\Core\Data\Ref as TarifflerRef;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ScopeRequired;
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

    public const string STEP_COMPENSATE_REVERSE_ALLOCATION = 'compensate:reverse_allocation';

    public const string STEP_COMPENSATE_CREDIT_NOTE = 'compensate:credit_note';

    public const string STEP_COMPENSATE_ADJUST_OBLIGATION = 'compensate:adjust_obligation';

    public const string KIND_ACQUIRING = 'acquiring';

    public const string KIND_B2B_INVOICE = 'b2b_invoice';

    public const string KIND_REFUND = 'refund';

    /** @var list<string> */
    public const array TERMINAL_STATES = ['succeeded', 'failed', 'compensated'];

    /** @var array<string, list<string>> */
    public const array ALLOWED_TRANSITIONS = [
        'invoiced' => ['requested', 'invoiced', 'unknown'],
        'intent_declared' => ['requested', 'invoiced', 'intent_declared', 'unknown'],
        'admitted' => ['requested', 'invoiced', 'intent_declared', 'unknown', 'admitted'],
        'dispatched' => ['admitted', 'dispatched', 'unknown'],
        'unknown' => ['requested', 'invoiced', 'intent_declared', 'admitted', 'unknown'],
        'succeeded' => ['admitted', 'dispatched', 'unknown', 'succeeded'],
        'failed' => ['requested', 'invoiced', 'intent_declared', 'admitted', 'dispatched', 'unknown', 'failed'],
        'compensated' => ['requested', 'invoiced', 'intent_declared', 'admitted', 'unknown', 'compensated'],
    ];

    /** @var list<string> */
    private const array AMBIGUOUS_PROBLEM_CODES = [
        'nonce_replayed',
        'command_conflict',
        'stale_authority_epoch',
        'parked_stale_epoch',
        'seller_not_active',
        'rate_limited',
        'too_many_requests',
        'timeout',
        'request_timeout',
        'lookup_unavailable',
        'store_unavailable',
    ];

    /**
     * @param  ?Closure(CheckoutPaymentRequest|CheckoutRefundRequest|string|null): array{seller_ref: string, authority_epoch: int, billing_account_ref?: string, buyer_snapshot?: array<string, mixed>, seller_snapshot?: array<string, mixed>}  $sellerResolver
     * @param  ?Closure(array<string, mixed>, array<string, mixed>): array<string, mixed>  $commitStep0
     * @param  ?Closure(string, string, int, array<string, mixed>, list<string>): ?array<string, mixed>  $updateSaga
     * @param  ?Closure(string, string): ?array<string, mixed>  $findSaga
     * @param  ?Closure(CheckoutRefundRequest, string): void  $refundFreezeVerifier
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

    /**
     * Deterministic, seller-scoped execution identifier guaranteed <= 64 printable ASCII chars
     * matching YooKassa's `Idempotence-Key` constraint (`/\A[!-~]{1,64}\z/`, M3).
     */
    public static function executionIdFor(string $acquisitionId, string $paymentReference): string
    {
        return 'ex_p_'.substr(hash('sha256', $acquisitionId.':payment:'.$paymentReference), 0, 56);
    }

    /**
     * Deterministic, seller-scoped refund execution identifier guaranteed <= 64 printable ASCII chars (M3).
     */
    public static function refundExecutionIdFor(string $acquisitionId, string $refundReference): string
    {
        return 'ex_r_'.substr(hash('sha256', $acquisitionId.':refund:'.$refundReference), 0, 56);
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
     * Distinguish deterministic non-retryable 4xx Rust rejections (e.g., `403 operation_denied`,
     * `400 invalid_composite`, `422 validation_invalid`) from ambiguous transport/5xx/409 failures (B1).
     */
    public static function isDeterministicRejection(ProblemException $e): bool
    {
        if ($e->retryable) {
            return false;
        }
        if ($e->status < 400 || $e->status >= 500 || in_array($e->status, [408, 409, 429], true)) {
            return false;
        }

        return ! in_array($e->problemCode, self::AMBIGUOUS_PROBLEM_CODES, true);
    }

    /**
     * Parse canonical Tariffler `evidence_ref` JSONB string into `Tariffler\Core\Data\Ref` (B4).
     */
    public static function parseTarifflerRef(mixed $raw): ?TarifflerRef
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            return TarifflerRef::fromKey($raw);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Exact `Composite` payload matching `crates/billium-api/src/adapters/host/receivables.rs:66–115`
     * and `crates/billium-ledger/src/application/mod.rs` (`serde(rename_all = "camelCase", deny_unknown_fields)`).
     *
     * @param  array<string, mixed>  $replay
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
        $snapshot = [
            'acquisitionId' => (string) ($replay['acquisition_id'] ?? ''),
            'acquisitionKind' => (string) ($replay['acquisition_kind'] ?? self::KIND_ACQUIRING),
            'documentProfile' => (string) ($replay['document_profile'] ?? 'ru_b2c_individual'),
            'documentType' => (string) ($replay['document_type'] ?? 'invoice'),
            'closingAct' => (bool) ($replay['closing_act'] ?? false),
            'orderRef' => (string) ($replay['order_ref'] ?? ''),
            'orderNumber' => (string) ($replay['order_number'] ?? ''),
            'paymentRef' => (string) ($replay['payment_ref'] ?? ''),
            'customerEmail' => is_string($replay['customer_email'] ?? null) ? $replay['customer_email'] : null,
            'placedAt' => (string) ($replay['placed_at'] ?? ''),
            'billingAccountRef' => $billingAccountRef,
            'lines' => $lines,
        ];
        if (is_array($replay['seller_snapshot'] ?? null) && $replay['seller_snapshot'] !== []) {
            $snapshot['sellerSnapshot'] = $replay['seller_snapshot'];
        }
        if (is_array($replay['buyer_snapshot'] ?? null) && $replay['buyer_snapshot'] !== []) {
            $snapshot['buyerSnapshot'] = $replay['buyer_snapshot'];
        }
        if (is_array($replay['tax_snapshot'] ?? null) && $replay['tax_snapshot'] !== []) {
            $snapshot['taxSnapshot'] = $replay['tax_snapshot'];
        }
        if (is_array($replay['terms_snapshot'] ?? null) && $replay['terms_snapshot'] !== []) {
            $snapshot['termsSnapshot'] = $replay['terms_snapshot'];
        }
        if (is_string($replay['approved_snapshot_digest'] ?? null) && $replay['approved_snapshot_digest'] !== '') {
            $snapshot['approvedSnapshotDigest'] = $replay['approved_snapshot_digest'];
        }
        if (is_string($replay['legal_document_ref'] ?? null) && $replay['legal_document_ref'] !== '') {
            $snapshot['legalDocumentRef'] = $replay['legal_document_ref'];
        }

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
                'snapshot' => $snapshot,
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
     * @param  array<string, mixed>  $replay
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
     * NEVER includes raw merchant secrets, Tariffler space IDs, or refund freeze tokens (B4).
     *
     * @param  array<string, mixed>  $replay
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
     * @param  array<string, mixed>  $replay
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
     * @param  array<string, mixed>  $replay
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
     * @param  array<string, mixed>  $replay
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
        $billingData = $this->resolveBillingAccountAndSnapshots($request, $sellerRef, $scope, 'ru_b2c_individual', false, true);
        $shadowOnly = $this->isShadowOnly();

        $acquisitionId = self::acquisitionIdFor($sellerRef, $request->paymentReference);
        $executionId = self::executionIdFor($acquisitionId, $request->paymentReference);
        $replay = $this->buildCheckoutReplayPayload(
            request: $request,
            acquisitionId: $acquisitionId,
            sellerRef: $sellerRef,
            authorityEpoch: $authorityEpoch,
            billingData: $billingData,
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

        // M1 & B3: Short-circuit terminal, already-admitted, unknown, or compensation-marked sagas BEFORE any Rust call!
        $currentState = (string) ($saga['state'] ?? 'requested');
        $storedReplay = self::decodeReplayPayload($saga['replay_payload'] ?? $replay);
        if ($storedReplay === []) {
            $storedReplay = $replay;
        }
        if ($this->shouldShortCircuitAcquiring($currentState) || is_array($storedReplay['compensation_intent'] ?? null)) {
            return $this->statusForExistingSaga($saga, $request->paymentReference, $request->currency);
        }

        $acquisitionId = (string) $saga['acquisition_id'];
        $version = (int) ($saga['version'] ?? 1);
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
        $invoiceRef = is_string($saga['invoice_ref'] ?? null) && $saga['invoice_ref'] !== ''
            ? $saga['invoice_ref']
            : self::invoiceRefFor($request->paymentReference);
        $executionId = is_string($storedReplay['execution_id'] ?? null) && $storedReplay['execution_id'] !== ''
            ? $storedReplay['execution_id']
            : $executionId;

        $this->assertOutsideDbTransaction();

        // Step 1: Atomic composite recordObligation + createInvoice + issueInvoice in Rust.
        if ($currentState === 'requested') {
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
                $expectedNextVersion = $version + 1;
                $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                    'state' => 'invoiced',
                    'invoice_ref' => $invoiceRef,
                    'min_required_seq' => $minSeq,
                ]);
                if (! $this->canAdvanceAfterIntermediateCas($cas, 'invoiced', $expectedNextVersion)) {
                    // M1: CAS lost OR superseded between UPDATE and reload — stop immediately, never issue Step 2!
                    return $this->statusForExistingSaga($cas['row'], $request->paymentReference, $request->currency);
                }
                $saga = $cas['row'];
                $version = $expectedNextVersion;
                $minSeq = max($minSeq, (int) ($saga['min_required_seq'] ?? 0));
                $currentState = 'invoiced';
            } catch (ProblemException $e) {
                if (self::isDeterministicRejection($e)) {
                    $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                        'state' => 'failed',
                        'min_required_seq' => $minSeq,
                    ]);
                    throw $e;
                }

                return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
            } catch (ConnectionException|RequestException|UnexpectedValueException $e) {
                return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
            }
        }

        // Step 2: Declare settlement intent in Rust.
        if ($currentState === 'invoiced') {
            try {
                $intentResp = $this->receivables->declareSettlementIntent(
                    $sellerRef,
                    $authorityEpoch,
                    self::commandKey($acquisitionId, self::STEP_INTENT),
                    $acquisitionId,
                    self::buildDeclareSettlementIntentInput($storedReplay),
                );
                $minSeq = max($minSeq, self::extractJournalSeq($intentResp));
                $expectedNextVersion = $version + 1;
                $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                    'state' => 'intent_declared',
                    'invoice_ref' => $invoiceRef,
                    'min_required_seq' => $minSeq,
                ]);
                if (! $this->canAdvanceAfterIntermediateCas($cas, 'intent_declared', $expectedNextVersion)) {
                    // M1: CAS lost OR superseded between UPDATE and reload — stop immediately, never issue Step 3!
                    return $this->statusForExistingSaga($cas['row'], $request->paymentReference, $request->currency);
                }
                $saga = $cas['row'];
                $version = $expectedNextVersion;
                $minSeq = max($minSeq, (int) ($saga['min_required_seq'] ?? 0));
                $currentState = 'intent_declared';
            } catch (ProblemException $e) {
                if (self::isDeterministicRejection($e)) {
                    $this->compensateAfterInvoiceRejection($acquisitionId, $sellerRef, $authorityEpoch, $version, $minSeq, $invoiceRef, $storedReplay, 'declare_settlement_intent_rejected:'.$e->problemCode);
                    throw $e;
                }

                return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
            } catch (ConnectionException|RequestException|UnexpectedValueException $e) {
                return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
            }
        }

        // Step 3: Admit payment execution in Rust (enqueues pull-mode Host SPI task `dispatch_payment`).
        if ($currentState === 'intent_declared') {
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
                $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                    'state' => 'admitted',
                    'invoice_ref' => $invoiceRef,
                    'execution_id' => $resolvedExecutionId,
                    'min_required_seq' => $minSeq,
                ]);
                if (! $cas['applied']) {
                    return $this->statusForExistingSaga($cas['row'], $request->paymentReference, $request->currency);
                }
            } catch (ProblemException $e) {
                if (self::isDeterministicRejection($e)) {
                    $this->compensateAfterInvoiceRejection($acquisitionId, $sellerRef, $authorityEpoch, $version, $minSeq, $invoiceRef, $storedReplay, 'admit_payment_rejected:'.$e->problemCode);
                    throw $e;
                }

                return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
            } catch (ConnectionException|RequestException|UnexpectedValueException $e) {
                return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
            }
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

        // M7: Reject shadow-originated rows in live mode so comparison data never leaks into production outcomes.
        if ($saga !== null && (bool) ($saga['shadow_only'] ?? false) && ! $this->isShadowOnly()) {
            return null;
        }

        $acquisitionId = $saga !== null
            ? (string) $saga['acquisition_id']
            : self::acquisitionIdFor($sellerRef, $reference);

        $projection = $this->loadPaymentProjection($sellerRef, $reference);
        $cursor = $this->loadProjectionCursor($sellerRef);
        $minRequiredSeq = (int) ($saga['min_required_seq'] ?? 0);
        $replay = $saga !== null ? self::decodeReplayPayload($saga['replay_payload'] ?? []) : [];

        // M7: Centralized barrier evaluation (unhalted cursor, applied_seq >= min_required_seq, no discrepancy, matching epoch & mode).
        $barrier = $this->evaluatePositiveConfirmationBarrier($saga, $projection, $cursor, $minRequiredSeq, $authorityEpoch);
        $currency = $barrier['projection_usable'] && is_string($projection['currency'] ?? null) && $projection['currency'] !== ''
            ? (string) $projection['currency']
            : (string) ($replay['currency'] ?? 'RUB');

        if ($barrier['projection_usable'] && $projection !== null) {
            $projState = (string) ($projection['execution_state'] ?? $projection['observed_state'] ?? '');
            if (in_array($projState, ['succeeded', 'captured'], true)) {
                $capturedMinor = isset($projection['captured_minor']) && is_numeric($projection['captured_minor'])
                    ? (int) $projection['captured_minor']
                    : 0;
                if ($capturedMinor > 0) {
                    return new CheckoutPaymentStatus(
                        status: 'captured',
                        billiumOperationRef: $reference,
                        currency: $currency,
                        capturedMinor: $capturedMinor,
                        confirmationUrl: null,
                    );
                }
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
            if ($sagaState === 'succeeded') {
                // B5 & M7: NEVER reconstruct capturedMinor from requested replay.amount_minor or a rejected projection!
                // Require passing authority/cursor/discrepancy barriers AND verified provider captured amount.
                $verifiedMinor = $this->extractVerifiedCapturedMinor($replay, $barrier, $projection);
                if ($barrier['positive_allowed'] && $verifiedMinor !== null && $verifiedMinor > 0) {
                    return new CheckoutPaymentStatus(
                        status: 'captured',
                        billiumOperationRef: $reference,
                        currency: $currency,
                        capturedMinor: $verifiedMinor,
                        confirmationUrl: null,
                    );
                }

                // Positive confirmation blocked by barrier or missing verified evidence -> withhold confirmation as pending.
                return new CheckoutPaymentStatus(
                    status: 'pending',
                    billiumOperationRef: $reference,
                    currency: $currency,
                    capturedMinor: null,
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
        // B5 & M7: Withhold positive confirmation if any authority/cursor/discrepancy barrier fails or amount is unverified.
        if ($mapped === 'captured') {
            $verifiedCaptured = isset($liveOutcome['captured_minor']) && $liveOutcome['captured_minor'] > 0
                ? $liveOutcome['captured_minor']
                : null;
            if (! $barrier['positive_allowed'] || $verifiedCaptured === null) {
                $mapped = 'pending';
            }
        }
        if (in_array($mapped, ['captured', 'failed', 'cancelled'], true)) {
            $confirmationUrl = null;
        }

        return new CheckoutPaymentStatus(
            status: $mapped === 'pending' && $confirmationUrl !== null ? 'requires_action' : $mapped,
            billiumOperationRef: $reference,
            currency: $liveOutcome['currency'] ?? $currency,
            capturedMinor: $mapped === 'captured' ? ($liveOutcome['captured_minor'] ?? null) : null,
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

        if ($request->amountMinor <= 0) {
            throw new DomainException('Refund amount_minor must be strictly positive.');
        }

        $freezeMeta = $this->verifyRefundFreeze($request, $sellerRef);

        $originalSaga = $this->loadSaga($sellerRef, $request->paymentReference);
        if ($originalSaga === null) {
            throw new DomainException('Original payment is unavailable for the authenticated seller.');
        }
        if ((string) $originalSaga['seller_ref'] !== $sellerRef) {
            throw new DomainException('Original payment belongs to a different seller.');
        }
        if ((bool) ($originalSaga['shadow_only'] ?? false) && ! $shadowOnly) {
            throw new DomainException('Original shadow payment cannot authorize a live refund.');
        }
        $originalReplay = self::decodeReplayPayload($originalSaga['replay_payload'] ?? []);
        $originalAmount = isset($originalReplay['amount_minor']) && is_numeric($originalReplay['amount_minor'])
            ? (int) $originalReplay['amount_minor']
            : null;
        if ($originalAmount !== null && $request->amountMinor > $originalAmount) {
            throw new DomainException('Refund amount exceeds original payment amount.');
        }

        $refundAcquisitionId = self::acquisitionIdFor($sellerRef, $request->refundReference);
        $executionId = self::refundExecutionIdFor($refundAcquisitionId, $request->refundReference);
        // B4: Retain freeze_token and tariffler_space_id locally in Commerce replay_payload ONLY;
        // buildAdmitPaymentExecutionInput() NEVER forwards them to Rust or the PSP.
        $replay = [
            'acquisition_id' => $refundAcquisitionId,
            'acquisition_kind' => self::KIND_REFUND,
            'seller_ref' => $sellerRef,
            'authority_epoch' => $authorityEpoch,
            'order_ref' => (string) ($originalSaga['order_ref'] ?? ''),
            'payment_ref' => $request->refundReference,
            'intent_ref' => self::intentRefFor($request->refundReference),
            'original_payment_ref' => $request->paymentReference,
            'original_amount_minor' => $originalAmount,
            'execution_id' => $executionId,
            'provider' => $this->config->defaultProvider,
            'amount_minor' => $request->amountMinor,
            'currency' => $request->currency,
            'reason' => $request->reason,
            'requested_at' => $request->requestedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'shadow_only' => $shadowOnly,
            'freeze_token' => $freezeMeta['freeze_token'],
            'tariffler_space_id' => $freezeMeta['tariffler_space_id'],
        ];
        foreach (['merchant_revision_ref', 'merchant_account_ref', 'capability_digest', 'driver_id', 'driver_contract_version', 'execution_profile'] as $bindingKey) {
            if (is_string($originalReplay[$bindingKey] ?? null) && trim($originalReplay[$bindingKey]) !== '') {
                $replay[$bindingKey] = $originalReplay[$bindingKey];
            }
        }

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

        // M1 & M6: Short-circuit terminal, already-admitted, or unknown refund sagas BEFORE any Rust call,
        // routing `succeeded` through the centralized positive-confirmation barrier (M6).
        $currentState = (string) ($saga['state'] ?? 'requested');
        if ($currentState !== 'requested') {
            return match ($currentState) {
                'succeeded' => $this->findRefundByReference($request->refundReference)
                    ?? new CheckoutRefundStatus('pending', $request->refundReference),
                'failed', 'compensated' => new CheckoutRefundStatus('failed', $request->refundReference),
                default => new CheckoutRefundStatus('pending', $request->refundReference),
            };
        }

        $version = (int) ($saga['version'] ?? 1);
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
        $storedReplay = self::decodeReplayPayload($saga['replay_payload'] ?? $replay);
        if ($storedReplay === []) {
            $storedReplay = $replay;
        }
        $executionId = is_string($storedReplay['execution_id'] ?? null) && $storedReplay['execution_id'] !== ''
            ? $storedReplay['execution_id']
            : $executionId;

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
        } catch (ProblemException $e) {
            if (self::isDeterministicRejection($e)) {
                $this->persistCasUpdate($refundAcquisitionId, $sellerRef, $version, [
                    'state' => 'failed',
                    'min_required_seq' => $minSeq,
                ]);
                throw $e;
            }
            $this->persistCasUpdate($refundAcquisitionId, $sellerRef, $version, [
                'state' => 'unknown',
                'min_required_seq' => $minSeq,
            ]);
        } catch (ConnectionException|RequestException|UnexpectedValueException) {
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
        if ($saga !== null && (bool) ($saga['shadow_only'] ?? false) && ! $this->isShadowOnly()) {
            return null;
        }

        $refundAcquisitionId = $saga !== null
            ? (string) $saga['acquisition_id']
            : self::acquisitionIdFor($sellerRef, $reference);

        $projection = $this->loadPaymentProjection($sellerRef, $reference);
        $cursor = $this->loadProjectionCursor($sellerRef);
        $minRequiredSeq = (int) ($saga['min_required_seq'] ?? 0);
        $replay = $saga !== null ? self::decodeReplayPayload($saga['replay_payload'] ?? []) : [];

        $barrier = $this->evaluatePositiveConfirmationBarrier($saga, $projection, $cursor, $minRequiredSeq, $authorityEpoch);

        if ($barrier['projection_usable'] && $projection !== null) {
            $projState = (string) ($projection['execution_state'] ?? $projection['observed_state'] ?? '');
            if (in_array($projState, ['succeeded', 'captured'], true)) {
                return new CheckoutRefundStatus('succeeded', $reference);
            }
            if (in_array($projState, ['failed', 'failed-terminal', 'canceled', 'cancelled'], true)) {
                return new CheckoutRefundStatus('failed', $reference);
            }
        }

        if ($saga !== null) {
            $state = (string) $saga['state'];
            if ($state === 'succeeded') {
                $verifiedMinor = $this->extractVerifiedCapturedMinor($replay, $barrier, $projection);
                if ($barrier['positive_allowed'] && $verifiedMinor !== null && $verifiedMinor > 0) {
                    return new CheckoutRefundStatus('succeeded', $reference);
                }

                return new CheckoutRefundStatus('pending', $reference);
            }
            if ($state === 'failed' || $state === 'compensated') {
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
            'captured' => $barrier['positive_allowed'] ? 'succeeded' : 'pending',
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
        $billingData = $this->resolveBillingAccountAndSnapshots($request, $sellerRef, $scope, 'ru_b2b_school', true, false);
        $shadowOnly = $this->isShadowOnly();

        $acquisitionId = self::acquisitionIdFor($sellerRef, $request->paymentReference);
        $replay = $this->buildCheckoutReplayPayload(
            request: $request,
            acquisitionId: $acquisitionId,
            sellerRef: $sellerRef,
            authorityEpoch: $authorityEpoch,
            billingData: $billingData,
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

        // M1: Short-circuit already-invoiced, terminal, or unknown B2B sagas BEFORE any Rust call.
        $currentState = (string) ($saga['state'] ?? 'requested');
        $invoiceRef = is_string($saga['invoice_ref'] ?? null) && $saga['invoice_ref'] !== ''
            ? $saga['invoice_ref']
            : self::invoiceRefFor($request->paymentReference);
        if ($currentState !== 'requested') {
            return match ($currentState) {
                'compensated' => new CheckoutPaymentStatus('cancelled', $invoiceRef, $request->currency),
                'failed' => new CheckoutPaymentStatus('failed', $invoiceRef, $request->currency),
                'succeeded' => $this->findPaymentByReference($request->paymentReference)
                    ?? new CheckoutPaymentStatus('pending', $invoiceRef, $request->currency),
                default => new CheckoutPaymentStatus('pending', $invoiceRef, $request->currency),
            };
        }

        $acquisitionId = (string) $saga['acquisition_id'];
        $version = (int) ($saga['version'] ?? 1);
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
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
        } catch (ProblemException $e) {
            if (self::isDeterministicRejection($e)) {
                $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                    'state' => 'failed',
                    'min_required_seq' => $minSeq,
                ]);
                throw $e;
            }

            return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
        } catch (ConnectionException|RequestException|UnexpectedValueException $e) {
            return $this->markUnknown($acquisitionId, $sellerRef, $version, $request, $minSeq, $invoiceRef, null, $e);
        }

        // Document PDF rendering runs asynchronously in PullHostSpiWorker (`render_document`).
        return new CheckoutPaymentStatus('pending', $invoiceRef, $request->currency);
    }

    /**
     * B1 & B3: When Step 2 or Step 3 receives a deterministic 4xx rejection after Step 1 issued an invoice,
     * FIRST durably persist `compensation_intent` via CAS before issuing `issueCreditNote` so a lost response
     * can NEVER be recovered forward into payment admission. Retain recoverable `compensation_evidence` when
     * compensation itself fails deterministically or ambiguously.
     *
     * @param  array<string, mixed>  $storedReplay
     */
    private function compensateAfterInvoiceRejection(
        string $acquisitionId,
        string $sellerRef,
        int $authorityEpoch,
        int $version,
        int $minSeq,
        string $invoiceRef,
        array $storedReplay,
        string $reason = 'downstream_step_rejected',
    ): void {
        $creditNoteKey = self::commandKey($acquisitionId, self::STEP_COMPENSATE_CREDIT_NOTE);
        $now = $this->nowTimestamp();
        $replayWithIntent = $storedReplay;
        $replayWithIntent['compensation_intent'] = [
            'started_at' => $now,
            'reason' => $reason,
            'invoice_ref' => $invoiceRef,
            'command_keys' => [
                'reverse_allocation' => self::commandKey($acquisitionId, self::STEP_COMPENSATE_REVERSE_ALLOCATION),
                'credit_note' => $creditNoteKey,
                'adjust_obligation' => self::commandKey($acquisitionId, self::STEP_COMPENSATE_ADJUST_OBLIGATION),
            ],
        ];

        // B3 & M1: Persist compensation intent via strict CAS BEFORE sending any remote compensation command!
        $expectedIntentVersion = $version + 1;
        $intentCas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
            'state' => 'unknown',
            'invoice_ref' => $invoiceRef,
            'min_required_seq' => $minSeq,
            'replay_payload' => $replayWithIntent,
        ]);
        $intentRowReplay = self::decodeReplayPayload($intentCas['row']['replay_payload'] ?? []);
        if (! $intentCas['applied']
            || (string) ($intentCas['row']['state'] ?? '') !== 'unknown'
            || (int) ($intentCas['row']['version'] ?? 0) !== $expectedIntentVersion
            || ! is_array($intentRowReplay['compensation_intent'] ?? null)
        ) {
            // Another writer transitioned the saga first — do not issue conflicting remote compensation.
            return;
        }
        $version = $expectedIntentVersion;
        $minSeq = max($minSeq, (int) ($intentCas['row']['min_required_seq'] ?? 0));

        try {
            $compResp = $this->receivables->issueCreditNote(
                $sellerRef,
                $authorityEpoch,
                $creditNoteKey,
                $acquisitionId,
                self::buildIssueCreditNoteInput($replayWithIntent, $invoiceRef),
            );
            $minSeq = max($minSeq, self::extractJournalSeq($compResp));
            $replayWithIntent['compensation_intent']['completed_at'] = $this->nowTimestamp();
            $replayWithIntent['compensation_evidence'] = [
                'status' => 'compensated',
                'action' => 'issueCreditNote',
                'command_key' => $creditNoteKey,
                'invoice_ref' => $invoiceRef,
                'journal_seq' => $minSeq,
                'recorded_at' => $this->nowTimestamp(),
            ];
            $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                'state' => 'compensated',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
                'replay_payload' => $replayWithIntent,
            ]);
        } catch (ProblemException $compErr) {
            $deterministic = self::isDeterministicRejection($compErr);
            $target = $deterministic ? 'failed' : 'unknown';
            $replayWithIntent['compensation_evidence'] = [
                'status' => $deterministic ? 'rejected_requires_compensation' : 'ambiguous_pending_recovery',
                'action' => 'issueCreditNote',
                'command_key' => $creditNoteKey,
                'invoice_ref' => $invoiceRef,
                'rejection_code' => $compErr->problemCode,
                'http_status' => $compErr->status,
                'requires_compensation' => true,
                'recorded_at' => $this->nowTimestamp(),
            ];
            $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                'state' => $target,
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
                'replay_payload' => $replayWithIntent,
            ]);
        } catch (ConnectionException|RequestException|UnexpectedValueException $compErr) {
            $replayWithIntent['compensation_evidence'] = [
                'status' => 'ambiguous_pending_recovery',
                'action' => 'issueCreditNote',
                'command_key' => $creditNoteKey,
                'invoice_ref' => $invoiceRef,
                'error' => $compErr->getMessage(),
                'requires_compensation' => true,
                'recorded_at' => $this->nowTimestamp(),
            ];
            $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                'state' => 'unknown',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
                'replay_payload' => $replayWithIntent,
            ]);
        }
    }

    private function shouldShortCircuitAcquiring(string $state): bool
    {
        return in_array($state, ['admitted', 'dispatched', 'unknown', 'succeeded', 'failed', 'compensated'], true);
    }

    /**
     * M1: Strictly validate that an intermediate CAS transition committed cleanly AND was not
     * superseded between UPDATE and reload by a competing terminal or compensation writer.
     *
     * @param  array{applied: bool, row: array<string, mixed>}  $cas
     */
    private function canAdvanceAfterIntermediateCas(array $cas, string $expectedState, int $expectedNextVersion): bool
    {
        if (! $cas['applied']) {
            return false;
        }
        $row = $cas['row'];
        if ((string) ($row['state'] ?? '') !== $expectedState || (int) ($row['version'] ?? 0) !== $expectedNextVersion) {
            return false;
        }
        $rowReplay = self::decodeReplayPayload($row['replay_payload'] ?? []);
        if (is_array($rowReplay['compensation_intent'] ?? null) || is_array($rowReplay['compensation_evidence'] ?? null)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $saga
     */
    private function statusForExistingSaga(array $saga, string $paymentRef, string $currency): CheckoutPaymentStatus
    {
        $state = (string) ($saga['state'] ?? 'unknown');
        if ($state === 'compensated') {
            return new CheckoutPaymentStatus('cancelled', $paymentRef, $currency);
        }
        if ($state === 'failed') {
            return new CheckoutPaymentStatus('failed', $paymentRef, $currency);
        }
        if ($state === 'succeeded') {
            return $this->findPaymentByReference($paymentRef)
                ?? new CheckoutPaymentStatus('pending', $paymentRef, $currency);
        }
        $confirmationUrl = is_string($saga['confirmation_url'] ?? null) && $saga['confirmation_url'] !== ''
            ? $saga['confirmation_url']
            : null;

        return new CheckoutPaymentStatus(
            status: $confirmationUrl !== null ? 'requires_action' : 'pending',
            billiumOperationRef: $paymentRef,
            currency: $currency,
            confirmationUrl: $confirmationUrl,
        );
    }

    /**
     * M2, M3 & M4: Resolve canonical billing profile (`bil_billing_profiles` + `bil_legal_entities`),
     * verified seller legal snapshot (including central `platform_seller`), authoritative tax snapshot
     * from Billing's `RussianTaxCalculator` + `TaxPolicyVersion`, authenticated custody scope, and
     * authenticated merchant/capability binding BEFORE committing Step 0.
     *
     * @param  array<string, mixed>  $scope
     * @return array{
     *   billing_account_ref: string,
     *   buyer_snapshot: array<string, mixed>,
     *   seller_snapshot: array<string, mixed>,
     *   tax_snapshot: array<string, mixed>,
     *   terms_snapshot: array<string, mixed>,
     *   merchant_binding: array<string, string>
     * }
     */
    private function resolveBillingAccountAndSnapshots(
        CheckoutPaymentRequest $request,
        string $sellerRef,
        array $scope,
        string $documentProfile,
        bool $closingAct,
        bool $resolveMerchantBinding = true,
    ): array {
        $buyerSnapshot = is_array($scope['buyer_snapshot'] ?? null) ? $scope['buyer_snapshot'] : [];
        $sellerSnapshot = is_array($scope['seller_snapshot'] ?? null) ? $scope['seller_snapshot'] : [];
        $billingAccountRef = is_string($scope['billing_account_ref'] ?? null) && trim($scope['billing_account_ref']) !== ''
            ? $scope['billing_account_ref']
            : null;
        $buyerScopeType = null;
        $buyerScopeId = null;

        if ($billingAccountRef === null) {
            $customer = $request->customerRef;
            if (! is_string($customer) || trim($customer) === '') {
                throw new DomainException('A billing customer is required to resolve canonical billing profile.');
            }
            $profile = $this->loadCanonicalBillingProfile($customer);
            $billingAccountRef = is_string($profile->billium_account_ref ?? null) && trim($profile->billium_account_ref) !== ''
                ? $profile->billium_account_ref
                : throw new DomainException('Canonical billing profile is missing billium_account_ref.');
            $buyerSnapshot = [
                'legalName' => (string) ($profile->legal_name ?? ''),
                'taxId' => (string) ($profile->inn ?? ''),
                'kpp' => is_string($profile->kpp ?? null) ? $profile->kpp : null,
                'bik' => is_string($profile->bik ?? null) ? $profile->bik : null,
                'accountNumber' => is_string($profile->account_number ?? null) ? $profile->account_number : null,
                'legalAddress' => (string) ($profile->legal_address ?? ''),
                'email' => is_string($profile->contact_email ?? null) && $profile->contact_email !== ''
                    ? $profile->contact_email
                    : $request->customerEmail,
            ];
            if ($closingAct && is_string($profile->owner_id ?? null) && Str::isUuid($profile->owner_id)) {
                $buyerScopeType = in_array((string) ($profile->owner_type ?? ''), ['school', 'ministry'], true)
                    ? (string) $profile->owner_type
                    : 'school';
                $buyerScopeId = strtolower($profile->owner_id);
            }
        } elseif ($closingAct && is_string($request->customerRef) && preg_match('/\A(school|ministry):(.+)\z/', $request->customerRef, $cm) === 1 && Str::isUuid($cm[2])) {
            $buyerScopeType = $cm[1];
            $buyerScopeId = strtolower($cm[2]);
        }

        // M2: Load verified seller legal snapshot for school, ministry, AND central platform_seller.
        $dbSellerProfile = $this->loadSellerLegalSnapshot($sellerRef, $scope);
        if ($sellerSnapshot === []) {
            $sellerSnapshot = $dbSellerProfile;
        } else {
            // Merge missing DB tax/legal attributes without overriding explicit caller overrides.
            $sellerSnapshot += $dbSellerProfile;
        }

        // M3: Compute authoritative tax classification using Billing's RussianTaxCalculator + TaxPolicyVersion
        // and verify exact monetary consistency against the accepted checkout quote BEFORE committing Step 0!
        $taxSnapshot = $this->buildAuthoritativeTaxSnapshot($request, $sellerRef, $sellerSnapshot, $documentProfile);

        $termsSnapshot = [
            'taxPoint' => $request->placedAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            'reportingPeriodEnd' => $request->placedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'),
            'billingAccountRef' => $billingAccountRef,
        ];
        // M2: Persist authenticated custody scopeType + scopeId together for central B2B school invoices.
        if ($buyerScopeId !== null && $buyerScopeType !== null) {
            $termsSnapshot['school_scope_id'] = $buyerScopeId;
            $termsSnapshot['scopeType'] = $buyerScopeType;
            $termsSnapshot['scopeId'] = $buyerScopeId;
        }
        if (preg_match('/\Aseller:(school|ministry):(.+)\z/', $sellerRef, $m) === 1) {
            $termsSnapshot['scopeType'] = $m[1];
            $termsSnapshot['scopeId'] = strtolower($m[2]);
        }

        // B2 & M4: Resolve authenticated payment merchant binding ONLY for payment operations (not B2B invoice-only).
        $merchantBinding = $resolveMerchantBinding
            ? $this->resolveAuthenticatedMerchantBinding($sellerRef, $scope)
            : [];

        return [
            'billing_account_ref' => $billingAccountRef,
            'buyer_snapshot' => $buyerSnapshot,
            'seller_snapshot' => $sellerSnapshot,
            'tax_snapshot' => $taxSnapshot,
            'terms_snapshot' => $termsSnapshot,
            'merchant_binding' => $merchantBinding,
        ];
    }

    /**
     * M3: Resolve authoritative tax classification from Billing's `RussianTaxCalculator` and `TaxPolicyVersion`.
     * Rejects unavailable seller tax classification or any mismatch against the checkout line amounts.
     *
     * @param  array<string, mixed>  $sellerSnapshot
     * @return array<string, mixed>
     */
    private function buildAuthoritativeTaxSnapshot(
        CheckoutPaymentRequest $request,
        string $sellerRef,
        array $sellerSnapshot,
        string $documentProfile,
    ): array {
        $taxPoint = $request->placedAt->setTimezone(new DateTimeZone('UTC'));
        $policyVersion = TaxPolicyVersion::at($taxPoint);

        $taxProfile = $sellerSnapshot;
        if (! isset($taxProfile['verifiedVatEvidence']) && function_exists('app') && app()->bound('config')) {
            $configuredEvidence = app('config')->get('edufy-billing-host.tax.verified_seller_evidence.'.$sellerRef, []);
            if (is_array($configuredEvidence) && $configuredEvidence !== []) {
                $taxProfile['verifiedVatEvidence'] = $configuredEvidence;
            }
        }

        $hasRegime = is_string($taxProfile['taxRegime'] ?? $taxProfile['tax_regime'] ?? null)
            && trim((string) ($taxProfile['taxRegime'] ?? $taxProfile['tax_regime'])) !== '';
        if (! $hasRegime) {
            throw new DomainException("Authoritative seller tax classification is unavailable for seller '{$sellerRef}'.");
        }

        $calculator = new RussianTaxCalculator;
        $taxLines = [];
        $noTaxReasons = [];
        $computedTaxSum = 0;

        foreach ($request->lines as $idx => $line) {
            $total = (int) ($line['total'] ?? 0);
            $tax = (int) ($line['tax'] ?? 0);
            $net = $total - $tax;
            if ($total <= 0 || $tax < 0 || $net < 0) {
                throw new DomainException('Checkout line has invalid monetary amounts.');
            }

            $component = (string) ($line['component'] ?? 'checkout.order');
            $category = is_string($line['operation_category'] ?? null) && $line['operation_category'] !== ''
                ? $line['operation_category']
                : TaxComputationInput::categoryForComponent($component);

            $input = SellerTaxInputResolver::sellerInput($sellerRef, $taxPoint, $category, $taxProfile);
            $rule = $calculator->resolveRule($input);

            $explicitCode = $line['tax_code'] ?? $line['taxCode'] ?? null;
            if (is_string($explicitCode) && $explicitCode !== '' && $explicitCode !== $rule->taxCode) {
                throw new DomainException(sprintf(
                    'Checkout line tax code %s contradicts authoritative tax policy %s.',
                    $explicitCode,
                    $rule->taxCode,
                ));
            }

            // Exclusive tax verification matching EdufyDocumentTaxSnapshotAdapter / half_up rounding.
            $expectedTax = $rule->rateBps === 0
                ? 0
                : (int) bcround(bcdiv(bcmul((string) $net, (string) $rule->rateBps, 6), '10000', 6), 0);

            if ($expectedTax !== $tax) {
                throw new DomainException(sprintf(
                    'Invoice tax snapshot differs from the accepted quote: line %s expected tax %d (%s @ %s), got %d.',
                    (string) ($line['id'] ?? ('line-'.($idx + 1))),
                    $expectedTax,
                    $rule->taxCode,
                    $rule->rateDecimal(),
                    $tax,
                ));
            }

            if ($rule->noTaxReason !== null) {
                $noTaxReasons[$rule->noTaxReason] = $rule->noTaxReason;
            }
            $computedTaxSum += $expectedTax;
            $taxLines[] = [
                'lineRef' => (string) ($line['id'] ?? ('line-'.($idx + 1))),
                'netMinor' => $net,
                'taxMinor' => $tax,
                'grossMinor' => $total,
                'taxCode' => $rule->taxCode,
                'rateDecimal' => $rule->rateDecimal(),
            ];
        }

        if ($computedTaxSum !== $request->taxMinor) {
            throw new DomainException('Invoice tax snapshot differs from the accepted quote.');
        }

        $taxSnapshot = [
            'taxPolicyVersion' => $policyVersion->value,
            'documentProfile' => $documentProfile,
            'resolver' => 'edufy.ru_tax_policy',
            'lines' => $taxLines,
        ];
        if ($noTaxReasons !== [] && $request->taxMinor === 0) {
            $taxSnapshot['noTaxReason'] = implode(' / ', array_values($noTaxReasons));
        }

        return $taxSnapshot;
    }

    /**
     * M4: Resolve authenticated merchant revision, account, and capability digest for persistence in Step 0.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, string>
     */
    private function resolveAuthenticatedMerchantBinding(string $sellerRef, array $scope): array
    {
        $rev = is_string($scope['merchant_revision_ref'] ?? null) ? trim($scope['merchant_revision_ref']) : '';
        $acc = is_string($scope['merchant_account_ref'] ?? null) ? trim($scope['merchant_account_ref']) : '';
        $cap = is_string($scope['capability_digest'] ?? null) ? trim($scope['capability_digest']) : '';
        if ($rev !== '' && $acc !== '' && $cap !== '') {
            $binding = [
                'merchant_revision_ref' => $rev,
                'merchant_account_ref' => $acc,
                'capability_digest' => $cap,
            ];
            if (is_string($scope['driver_id'] ?? null) && trim($scope['driver_id']) !== '') {
                $binding['driver_id'] = trim($scope['driver_id']);
            }
            if (is_string($scope['driver_contract_version'] ?? null) && trim($scope['driver_contract_version']) !== '') {
                $binding['driver_contract_version'] = trim($scope['driver_contract_version']);
            }

            return $binding;
        }

        $configuredRev = $rev;
        if ($configuredRev === '' && function_exists('app') && app()->bound('config')) {
            $configuredRev = trim((string) (
                app('config')->get('edufy-billing-host.execution.checkout_merchant_revision')
                ?? ''
            ));
        }
        if ($configuredRev === '') {
            return [];
        }

        $binding = ['merchant_revision_ref' => $configuredRev];
        foreach (['merchant_account_ref', 'capability_digest', 'driver_id', 'driver_contract_version'] as $field) {
            if (is_string($scope[$field] ?? null) && trim($scope[$field]) !== '') {
                $binding[$field] = trim($scope[$field]);
            }
        }

        return $binding;
    }

    private function loadCanonicalBillingProfile(string $customer): object
    {
        $db = $this->connection();
        $school = str_starts_with($customer, 'school:');
        $id = $school ? substr($customer, 7) : CanonicalRef::commerzUserId($customer);
        $rows = $db->table('bil_billing_profiles as p')
            ->join('bil_legal_entities as e', 'e.id', '=', 'p.legal_entity_id')
            ->where('e.owner_id', $id)
            ->whereIn('e.owner_type', $school ? ['school'] : ['parent', 'student', 'tutor'])
            ->whereIn('e.status', ['active_individual', 'verified'])
            ->whereNull('p.archived_at')
            ->where('p.is_default', true)
            ->select(['p.*', 'e.legal_name', 'e.legal_address', 'e.inn', 'e.kpp', 'e.owner_type', 'e.owner_id'])
            ->limit(2)
            ->get();

        if ($rows->count() !== 1) {
            throw new DomainException("Canonical billing profile could not be uniquely resolved for customer '{$customer}'.");
        }

        return $rows->first();
    }

    /**
     * M2 & M3: Resolve verified seller legal & tax snapshot for school, ministry, AND central `platform_seller`.
     * Rejects ambiguous ownership (multiple eligible legal entities or default profiles) BEFORE Step 0!
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    private function loadSellerLegalSnapshot(string $sellerRef, array $scope = []): array
    {
        $ownerType = null;
        $ownerId = null;
        if (preg_match('/\Aseller:(school|ministry|platform_seller):(.+)\z/', $sellerRef, $m) === 1) {
            $ownerType = $m[1];
            $ownerId = $m[2];
        } elseif ($sellerRef === $this->config->defaultSellerRef
            || $sellerRef === 'seller:edufy_platform'
            || $sellerRef === 'seller:platform:central'
        ) {
            $ownerType = 'platform_seller';
            $explicitOwnerId = is_string($scope['seller_owner_id'] ?? null) && trim($scope['seller_owner_id']) !== ''
                ? trim($scope['seller_owner_id'])
                : (function_exists('app') && app()->bound('config')
                    ? trim((string) app('config')->get('edufy-billing-host.platform_seller_owner_id', ''))
                    : '');
            if ($explicitOwnerId !== '') {
                $ownerId = $explicitOwnerId;
            }
        }

        if ($ownerType !== null) {
            try {
                $db = $this->connection();
                if ($this->tableExists($db, 'bil_legal_entities')) {
                    $entityQuery = $db->table('bil_legal_entities')
                        ->where('owner_type', $ownerType)
                        ->whereIn('status', ['active_individual', 'verified']);
                    if ($ownerId !== null) {
                        $entityQuery->where('owner_id', $ownerId);
                    }
                    $entities = $entityQuery->limit(2)->get();
                    if ($entities->count() > 1) {
                        throw new DomainException("Ambiguous seller legal entity ownership for seller '{$sellerRef}': multiple eligible '{$ownerType}' records exist.");
                    }
                    if ($entities->count() === 1) {
                        $entity = $entities->first();
                        $profile = null;
                        if ($this->tableExists($db, 'bil_billing_profiles')) {
                            $profiles = $db->table('bil_billing_profiles')
                                ->where('legal_entity_id', $entity->id)
                                ->whereNull('archived_at')
                                ->where('is_default', true)
                                ->limit(2)
                                ->get();
                            if ($profiles->count() > 1) {
                                throw new DomainException("Ambiguous default billing profile for seller '{$sellerRef}': multiple active default profiles exist.");
                            }
                            if ($ownerType === 'platform_seller' && $profiles->count() !== 1) {
                                throw new DomainException("Central platform seller '{$sellerRef}' requires exactly one active default billing profile.");
                            }
                            $profile = $profiles->first();
                        }

                        $snapshot = array_filter([
                            'legalName' => $entity->legal_name ?? null,
                            'taxId' => $entity->inn ?? null,
                            'kpp' => $entity->kpp ?? null,
                            'legalAddress' => $entity->legal_address ?? null,
                            'bankName' => $profile->bank_name ?? null,
                            'bik' => $profile->bik ?? null,
                            'accountNumber' => $profile->account_number ?? null,
                            'corrAccount' => $profile->corr_account_number ?? null,
                            'eksAccountNumber' => $profile->eks_account_number ?? null,
                            'taxRegime' => $entity->tax_regime ?? null,
                        ], static fn (mixed $v): bool => is_string($v) && $v !== '');

                        if (($entity->status ?? null) === 'verified'
                            && is_string($entity->edu_license_number ?? null)
                            && trim($entity->edu_license_number) !== ''
                            && is_string($entity->edu_license_issued_at ?? null)
                            && trim($entity->edu_license_issued_at) !== ''
                        ) {
                            $snapshot['verifiedEducationLicense'] = $entity->edu_license_number;
                            $snapshot['eduLicenseIssuedAt'] = substr($entity->edu_license_issued_at, 0, 10);
                        }

                        return $snapshot;
                    }
                }
            } catch (DomainException $e) {
                throw $e;
            } catch (Throwable) {
                // Fall through to host config snapshot if legal entities table is unavailable.
            }
        }

        if (function_exists('app') && app()->bound('config')) {
            $configured = app('config')->get('edufy-billing-host.seller_snapshot', []);
            if (is_array($configured)) {
                return $configured;
            }
        }

        return [];
    }

    /**
     * @param array{
     *   billing_account_ref: string,
     *   buyer_snapshot: array<string, mixed>,
     *   seller_snapshot: array<string, mixed>,
     *   tax_snapshot: array<string, mixed>,
     *   terms_snapshot: array<string, mixed>,
     *   merchant_binding?: array<string, string>
     * } $billingData
     * @return array<string, mixed>
     */
    private function buildCheckoutReplayPayload(
        CheckoutPaymentRequest $request,
        string $acquisitionId,
        string $sellerRef,
        int $authorityEpoch,
        array $billingData,
        string $acquisitionKind,
        ?string $executionId,
        bool $shadowOnly,
        string $documentProfile,
        bool $closingAct,
    ): array {
        $obligationRef = self::obligationRefFor($request->paymentReference);
        $invoiceRef = self::invoiceRefFor($request->paymentReference);
        $legalDocumentRef = 'legal:'.$request->paymentReference;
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
        $approvedSnapshotDigest = 'sha256:'.hash('sha256', json_encode([
            'sellerRef' => $sellerRef,
            'legalDocumentRef' => $legalDocumentRef,
            'invoiceRef' => $invoiceRef,
            'billingAccountRef' => $billingData['billing_account_ref'],
            'currency' => $request->currency,
            'amountMinor' => $request->amountMinor,
            'taxMinor' => $request->taxMinor,
            'sellerSnapshot' => $billingData['seller_snapshot'],
            'buyerSnapshot' => $billingData['buyer_snapshot'],
            'taxSnapshot' => $billingData['tax_snapshot'],
            'termsSnapshot' => $billingData['terms_snapshot'],
            'lines' => array_values($request->lines),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $payload = [
            'acquisition_id' => $acquisitionId,
            'acquisition_kind' => $acquisitionKind,
            'seller_ref' => $sellerRef,
            'authority_epoch' => $authorityEpoch,
            'billing_account_ref' => $billingData['billing_account_ref'],
            'customer_ref' => $customerRef,
            'customer_email' => $request->customerEmail,
            'order_ref' => $request->orderRef,
            'order_number' => $request->orderNumber,
            'payment_ref' => $request->paymentReference,
            'obligation_ref' => $obligationRef,
            'invoice_ref' => $invoiceRef,
            'legal_document_ref' => $legalDocumentRef,
            'intent_ref' => $intentRef,
            'execution_id' => $executionId,
            'provider' => $this->config->defaultProvider,
            'component_ref' => $primaryComponent,
            'currency' => $request->currency,
            'amount_minor' => $request->amountMinor,
            'tax_minor' => $request->taxMinor,
            'terms_digest' => $termsDigest,
            'approved_snapshot_digest' => $approvedSnapshotDigest,
            'placed_at' => $placedAtUtc,
            'document_profile' => $documentProfile,
            'document_type' => 'invoice',
            'closing_act' => $closingAct,
            'shadow_only' => $shadowOnly,
            'seller_snapshot' => $billingData['seller_snapshot'],
            'buyer_snapshot' => $billingData['buyer_snapshot'],
            'tax_snapshot' => $billingData['tax_snapshot'],
            'terms_snapshot' => $billingData['terms_snapshot'],
            'lines' => array_values($request->lines),
        ];

        // M4: Persist authentic merchant, capability, and fiscal-plan binding when resolved at Step 0.
        foreach ($billingData['merchant_binding'] ?? [] as $k => $v) {
            if (is_string($v) && $v !== '') {
                $payload[$k] = $v;
            }
        }

        return $payload;
    }

    private function isShadowOnly(): bool
    {
        return $this->config->shadowOnly;
    }

    /**
     * B2: Strictly authenticate seller context — NEVER fall back to platform seller when tenant context is missing!
     * Matches `EdufyCallerContext::current()`: `active` -> tenant seller, `central` -> explicit central seller,
     * any missing/unselected state -> `ScopeRequired`.
     *
     * @return array{seller_ref: string, authority_epoch: int, billing_account_ref?: string, buyer_snapshot?: array<string, mixed>, seller_snapshot?: array<string, mixed>}
     */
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

        if ($this->tenant === null) {
            throw new ScopeRequired;
        }

        $state = $this->tenant->current();
        $sellerRef = match ($state->kind) {
            ContextKind::Active => $this->activeTenantSeller($state),
            ContextKind::Central => $this->explicitCentralSeller(),
            default => throw new ScopeRequired,
        };

        return [
            'seller_ref' => $sellerRef,
            'authority_epoch' => $this->config->authorityEpochFor($sellerRef),
        ];
    }

    private function activeTenantSeller(object $state): string
    {
        $identity = $state->context?->identity ?? null;
        $ns = is_string($identity?->namespace ?? null) ? $identity->namespace : '';
        $id = is_string($identity?->id ?? null) ? $identity->id : '';
        if (! in_array($ns, ['school', 'ministry'], true) || trim($id) === '') {
            throw new LogicException("Unsupported Billium-Rust seller namespace '{$ns}'.");
        }

        return 'seller:'.$ns.':'.$id;
    }

    private function explicitCentralSeller(): string
    {
        $seller = trim($this->config->defaultSellerRef);
        if ($seller === '') {
            throw new LogicException('Central Billium-Rust execution requires a configured default_seller_ref.');
        }

        return $seller;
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

    /**
     * B4: Validate Tariffler refund freeze using canonical `Tariffler\Core\Data\Ref` JSONB comparison.
     *
     * @return array{freeze_token: string, tariffler_space_id: ?string}
     */
    private function verifyRefundFreeze(CheckoutRefundRequest $request, string $sellerRef): array
    {
        $spaceId = $this->tarifflerSpaceId();
        if ($this->refundFreezeVerifier !== null) {
            ($this->refundFreezeVerifier)($request, $sellerRef);

            return [
                'freeze_token' => $request->freezeToken,
                'tariffler_space_id' => $spaceId,
            ];
        }

        if (trim($request->freezeToken) === '') {
            throw new DomainException('Refund authorization freeze token is required.');
        }

        $db = $this->connection();
        $query = $db->table('trf_grant_freezes')
            ->where('id', $request->freezeToken)
            ->where('state', 'frozen')
            ->where('reason', 'checkout_refund');
        if ($spaceId !== null) {
            $query->where('space_id', $spaceId);
        }
        $freeze = $query->first();
        if ($freeze === null) {
            throw new DomainException('Refund authorization is no longer active.');
        }

        $expectedEvidence = new TarifflerRef('edufy', 'refund', $request->refundReference);
        $actualEvidence = self::parseTarifflerRef($freeze->evidence_ref ?? null);
        if ($actualEvidence === null || $actualEvidence->key() !== $expectedEvidence->key()) {
            throw new DomainException('Refund freeze evidence does not match refund reference.');
        }

        if (isset($freeze->amount_minor) && bccomp((string) $freeze->amount_minor, '0', 0) <= 0) {
            throw new DomainException('Refund freeze amount must be strictly positive.');
        }

        $resolvedSpace = is_string($freeze->space_id ?? null) && $freeze->space_id !== ''
            ? $freeze->space_id
            : $spaceId;

        return [
            'freeze_token' => $request->freezeToken,
            'tariffler_space_id' => $resolvedSpace,
        ];
    }

    private function tarifflerSpaceId(): ?string
    {
        if (function_exists('config') && function_exists('app') && app()->bound('config')) {
            $value = config('tariffler.space_id');
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * M6: Single unified positive-confirmation predicate across projection, persisted provider evidence,
     * receipt recovery, and duplicate submission. Whenever a projection row exists, its `source_seq`
     * MUST be covered by `cursor.applied_seq` before permitting ANY positive confirmation fallback!
     *
     * @param  array<string, mixed>|null  $saga
     * @param  array<string, mixed>|null  $projection
     * @param  array{applied_seq: int, halted_gap: bool, exists: bool}  $cursor
     * @return array{projection_usable: bool, positive_allowed: bool, epoch_matches: bool}
     */
    private function evaluatePositiveConfirmationBarrier(
        ?array $saga,
        ?array $projection,
        array $cursor,
        int $minRequiredSeq,
        int $currentAuthorityEpoch,
    ): array {
        $epochMatches = $saga === null || (int) ($saga['authority_epoch'] ?? 0) === $currentAuthorityEpoch;
        $hasDiscrepancy = $projection !== null && (bool) ($projection['has_open_discrepancy'] ?? false);
        $halted = $cursor['halted_gap'];
        $requiredSeq = $projection !== null
            ? max($minRequiredSeq, (int) ($projection['source_seq'] ?? 0))
            : $minRequiredSeq;
        $cursorBehind = ($cursor['exists'] || $projection !== null) && $cursor['applied_seq'] < $requiredSeq;

        $positiveAllowed = $epochMatches
            && ! $halted
            && ! $hasDiscrepancy
            && ! $cursorBehind;

        $projectionUsable = $projection !== null && $positiveAllowed;

        return [
            'projection_usable' => $projectionUsable,
            'positive_allowed' => $positiveAllowed,
            'epoch_matches' => $epochMatches,
        ];
    }

    /**
     * B5 & M7: Extract verified captured minor ONLY from a barrier-passing projection or
     * durably persisted verified provider evidence — NEVER from unverified requested `amount_minor`
     * and NEVER from a rejected projection.
     *
     * @param  array<string, mixed>  $replay
     * @param  array{projection_usable: bool, positive_allowed: bool, epoch_matches: bool}  $barrier
     * @param  array<string, mixed>|null  $projection
     */
    private function extractVerifiedCapturedMinor(array $replay, array $barrier, ?array $projection): ?int
    {
        if (! $barrier['positive_allowed']) {
            return null;
        }
        if ($barrier['projection_usable'] && $projection !== null && isset($projection['captured_minor']) && is_numeric($projection['captured_minor'])) {
            $projMinor = (int) $projection['captured_minor'];

            return $projMinor > 0 ? $projMinor : null;
        }
        $verified = $replay['verified_dispatch']['verified_amount_minor'] ?? null;
        if (is_int($verified) || (is_string($verified) && ctype_digit($verified))) {
            $minor = (int) $verified;

            return $minor > 0 ? $minor : null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $sagaRow
     * @param  array<string, mixed>  $outboxEvent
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
     * M1: Validate immutable scope AND financial inputs on duplicate references.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $expected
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
        if (isset($existing['order_ref']) && (string) $existing['order_ref'] !== (string) $expected['order_ref']) {
            throw new DomainException('Acquisition order_ref mismatch for existing payment reference.');
        }

        $existingReplay = self::decodeReplayPayload($existing['replay_payload'] ?? []);
        $expectedReplay = self::decodeReplayPayload($expected['replay_payload'] ?? []);
        if ($existingReplay !== [] && $expectedReplay !== []) {
            if (isset($existingReplay['amount_minor'], $expectedReplay['amount_minor'])
                && (int) $existingReplay['amount_minor'] !== (int) $expectedReplay['amount_minor']) {
                throw new DomainException('Acquisition amount_minor mismatch for existing payment reference.');
            }
            if (isset($existingReplay['currency'], $expectedReplay['currency'])
                && (string) $existingReplay['currency'] !== (string) $expectedReplay['currency']) {
                throw new DomainException('Acquisition currency mismatch for existing payment reference.');
            }
            if (isset($existingReplay['tax_minor'], $expectedReplay['tax_minor'])
                && (int) $existingReplay['tax_minor'] !== (int) $expectedReplay['tax_minor']) {
                throw new DomainException('Acquisition tax_minor mismatch for existing payment reference.');
            }
            if (isset($existingReplay['terms_digest'], $expectedReplay['terms_digest'])
                && (string) $existingReplay['terms_digest'] !== (string) $expectedReplay['terms_digest']) {
                throw new DomainException('Acquisition terms_digest mismatch for existing payment reference.');
            }
            if (isset($existingReplay['original_payment_ref'], $expectedReplay['original_payment_ref'])
                && (string) $existingReplay['original_payment_ref'] !== (string) $expectedReplay['original_payment_ref']) {
                throw new DomainException('Refund original_payment_ref mismatch for existing refund reference.');
            }
        }
    }

    /**
     * Seller-scoped CAS update with monotonic `min_required_seq` (M1, M2).
     * Explicitly reports whether the conditional update won (`applied: true|false`)
     * so callers NEVER issue subsequent financial commands after losing a CAS race.
     *
     * @param  array<string, mixed>  $fields
     * @return array{applied: bool, row: array<string, mixed>}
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
            if ($updated === null) {
                return [
                    'applied' => true,
                    'row' => $fields + [
                        'acquisition_id' => $acquisitionId,
                        'seller_ref' => $sellerRef,
                        'version' => $expectedVersion + 1,
                    ],
                ];
            }
            $applied = (bool) ($updated['_cas_applied'] ?? (
                (string) ($updated['state'] ?? '') === $targetState
                && (int) ($updated['version'] ?? 0) === $expectedVersion + 1
            ));
            unset($updated['_cas_applied']);

            return ['applied' => $applied, 'row' => $updated];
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
        if (array_key_exists('replay_payload', $fields) && $fields['replay_payload'] !== null) {
            $setClauses[] = 'replay_payload = ?';
            $bindings[] = is_string($fields['replay_payload'])
                ? $fields['replay_payload']
                : json_encode($fields['replay_payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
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
            $reloadedArr = (array) $reloaded;
            $strictlyApplied = $affected === 1
                && (string) ($reloadedArr['state'] ?? '') === $targetState
                && (int) ($reloadedArr['version'] ?? 0) === ($expectedVersion + 1);

            return [
                'applied' => $strictlyApplied,
                'row' => $reloadedArr,
            ];
        }
        if ($affected === 0) {
            throw new DomainException("Acquisition saga {$acquisitionId} not found for seller {$sellerRef}.");
        }

        return [
            'applied' => true,
            'row' => $fields + [
                'acquisition_id' => $acquisitionId,
                'seller_ref' => $sellerRef,
                'version' => $expectedVersion + 1,
            ],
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
        if (! $this->tableExists($db, $table)) {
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

    /** @return array{applied_seq: int, halted_gap: bool, exists: bool} */
    private function loadProjectionCursor(string $sellerRef): array
    {
        if ($this->findSaga !== null && $this->db === null) {
            return ['applied_seq' => 0, 'halted_gap' => false, 'exists' => false];
        }

        $db = $this->connection();
        $table = $this->cursorTable($db);
        if (! $this->tableExists($db, $table)) {
            return ['applied_seq' => 0, 'halted_gap' => false, 'exists' => false];
        }

        $row = $db->table($table)->where('seller_ref', $sellerRef)->first();
        if ($row === null) {
            return ['applied_seq' => 0, 'halted_gap' => false, 'exists' => false];
        }

        return [
            'applied_seq' => (int) ($row->applied_seq ?? 0),
            'halted_gap' => (bool) ($row->halted_gap ?? false),
            'exists' => true,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $receipts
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
                if (! isset($result['status']) || $result['status'] === 'pending') {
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
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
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

    public function issueRefundCreditNote(RefundFinalizeRequest $request): void
    {
        $this->assertOutsideDbTransaction();
        $sellerRef = $this->config->defaultSellerRef;
        $authorityEpoch = $this->config->authorityEpochFor($sellerRef);
        $acquisitionId = self::acquisitionIdFor($sellerRef, $request->paymentReference);
        $saga = $this->loadSaga($sellerRef, $request->paymentReference);
        $replay = $saga !== null ? self::decodeReplayPayload($saga['replay_payload'] ?? []) : [];
        $billingAccountRef = (string) ($replay['billing_account_ref'] ?? '');
        $invoiceRef = (string) ($saga['invoice_ref'] ?? ($replay['invoice_ref'] ?? self::invoiceRefFor($request->paymentReference)));
        $obligationRef = (string) ($replay['obligation_ref'] ?? self::obligationRefFor($request->paymentReference));
        if ($billingAccountRef === '') {
            $projection = $this->loadPaymentProjection($sellerRef, $request->paymentReference);
            if ($projection !== null) {
                $billingAccountRef = (string) ($projection['billing_account_ref'] ?? '');
                if (isset($projection['invoice_ref']) && is_string($projection['invoice_ref']) && $projection['invoice_ref'] !== '') {
                    $invoiceRef = $projection['invoice_ref'];
                }
            }
        }
        if ($billingAccountRef === '') {
            throw new DomainException('Original payment billing_account_ref is required to issue a refund credit note.');
        }

        $this->receivables->issueCreditNote(
            $sellerRef,
            $authorityEpoch,
            self::commandKey($acquisitionId, 'refund_credit_note:'.$request->refundReference),
            $acquisitionId,
            [
                'billingAccountRef' => $billingAccountRef,
                'creditNoteRef' => 'cn:'.$request->refundReference,
                'invoiceRef' => $invoiceRef,
                'mode' => 'reverse_allocations',
                'lines' => [
                    [
                        'obligationRef' => $obligationRef,
                        'money' => [
                            'currency' => 'RUB',
                            'minor' => (string) $request->refundAmountMinor,
                        ],
                    ],
                ],
                'reason' => 'refund_settled',
                'legalDocumentRef' => null,
            ],
        );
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
        if (! is_string($value) || trim($value) === '' || str_contains($value, "\0")) {
            throw new DomainException("Missing or invalid required string field '{$key}'.");
        }

        return $value;
    }

    /** @param array<string, mixed> $source */
    private static function requirePositiveInt(array $source, string $key): int
    {
        $value = $source[$key] ?? null;
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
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
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new DomainException("Missing or invalid required integer field '{$key}'.");
        }
        $int = (int) $value;
        if ($int < 0) {
            throw new DomainException("Field '{$key}' must be non-negative.");
        }

        return $int;
    }
}
