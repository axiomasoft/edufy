<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Payments\CheckoutPaymentStatus;
use Billing\Contracts\Payments\CheckoutRefundRequest;
use Billing\Contracts\Payments\CheckoutRefundStatus;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ProblemException;
use Billium\Laravel\ReceivablesClient;
use Closure;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Ramsey\Uuid\Uuid;
use Tenant\Contracts\Runtime\TenantRuntime;
use UnexpectedValueException;

/**
 * Billium-Rust payment facade implementing the 4-step acquisition saga (S03 §2.2).
 *
 * Step 0 commits `commerce.bil_acquisitions(state='requested')` + outbox BEFORE the first Rust call.
 * Steps 1–3 call Billium-Rust inline (< 3s) with deterministic command keys and causation_ref.
 * Step 4 (PSP/PDF/ATOL egress) NEVER executes inside PHP-FPM; it runs strictly via PullHostSpiWorker.
 */
final readonly class BilliumRustPaymentFacade implements BillingPaymentPort
{
    public const string STEP_INVOICE = 'invoice';
    public const string STEP_INTENT = 'intent';
    public const string STEP_ADMIT = 'admit';

    /**
     * @param ?Closure(CheckoutPaymentRequest|CheckoutRefundRequest|string|null): array{seller_ref: string, authority_epoch: int, billing_account_ref?: string} $sellerResolver
     * @param ?Closure(array<string, mixed>, array<string, mixed>): array<string, mixed> $commitStep0
     * @param ?Closure(string, array<string, mixed>): void $updateSaga
     * @param ?Closure(string): ?array<string, mixed> $findSaga
     */
    public function __construct(
        private ReceivablesClient $receivables,
        private ExecutionTaskClient $execution,
        private EdufyBilliumRustConfig $config,
        private ?TenantRuntime $tenant = null,
        private ?Closure $sellerResolver = null,
        private ?Closure $commitStep0 = null,
        private ?Closure $updateSaga = null,
        private ?Closure $findSaga = null,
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

    public function initiateAcquiringPayment(CheckoutPaymentRequest $request): CheckoutPaymentStatus
    {
        $this->assertValidLines($request);
        $scope = $this->resolveScope($request);
        $sellerRef = $scope['seller_ref'];
        $authorityEpoch = $scope['authority_epoch'];
        $billingAccountRef = $scope['billing_account_ref'] ?? ($request->customerRef ?? 'account:'.$request->paymentReference);

        $acquisitionId = self::acquisitionIdFor($sellerRef, $request->paymentReference);
        $executionId = self::executionIdFor($acquisitionId, $request->paymentReference);

        // Step 0: Commit local Commerce saga row + outbox BEFORE any Rust network call.
        $saga = $this->persistStep0(
            [
                'acquisition_id' => $acquisitionId,
                'seller_ref' => $sellerRef,
                'authority_epoch' => $authorityEpoch,
                'order_ref' => $request->orderRef,
                'payment_ref' => $request->paymentReference,
                'state' => 'requested',
                'version' => 1,
                'min_required_seq' => 0,
                'invoice_ref' => null,
                'execution_id' => null,
                'confirmation_url' => null,
            ],
            [
                'event_type' => 'billing.acquisition.requested',
                'acquisition_id' => $acquisitionId,
                'seller_ref' => $sellerRef,
                'authority_epoch' => $authorityEpoch,
                'order_ref' => $request->orderRef,
                'payment_ref' => $request->paymentReference,
                'amount_minor' => $request->amountMinor,
                'currency' => $request->currency,
            ],
        );

        $acquisitionId = (string) $saga['acquisition_id'];
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
        $invoiceRef = is_string($saga['invoice_ref'] ?? null) ? $saga['invoice_ref'] : 'invoice:'.$request->paymentReference;

        $this->assertOutsideDbTransaction();

        // Step 1: Atomic composite recordObligation + createInvoice + issueInvoice in Rust.
        try {
            $invoiceResp = $this->receivables->issueInvoiceForObligation(
                $sellerRef,
                $authorityEpoch,
                self::commandKey($acquisitionId, self::STEP_INVOICE),
                $acquisitionId,
                [
                    'acquisition_id' => $acquisitionId,
                    'billing_account_ref' => $billingAccountRef,
                    'customer_ref' => $request->customerRef,
                    'order_ref' => $request->orderRef,
                    'payment_ref' => $request->paymentReference,
                    'invoice_ref' => $invoiceRef,
                    'currency' => $request->currency,
                    'amount_minor' => $request->amountMinor,
                    'tax_minor' => $request->taxMinor,
                    'placed_at' => $request->placedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                    'lines' => $request->lines,
                ],
            );
            $minSeq = max($minSeq, self::extractJournalSeq($invoiceResp));
            $invoiceRef = self::extractInvoiceRef($invoiceResp) ?? $invoiceRef;
            $this->persistUpdate($acquisitionId, [
                'state' => 'invoiced',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
            ]);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException $e) {
            return $this->markUnknown($acquisitionId, $request, $minSeq, $invoiceRef, null, $e);
        }

        // Step 2: Declare settlement intent in Rust.
        try {
            $intentResp = $this->receivables->declareSettlementIntent(
                $sellerRef,
                $authorityEpoch,
                self::commandKey($acquisitionId, self::STEP_INTENT),
                $acquisitionId,
                [
                    'acquisition_id' => $acquisitionId,
                    'billing_account_ref' => $billingAccountRef,
                    'intent_ref' => 'intent:'.$request->paymentReference,
                    'invoice_ref' => $invoiceRef,
                    'currency' => $request->currency,
                    'requested_minor' => $request->amountMinor,
                ],
            );
            $minSeq = max($minSeq, self::extractJournalSeq($intentResp));
            $this->persistUpdate($acquisitionId, [
                'state' => 'intent_declared',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
            ]);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException $e) {
            return $this->markUnknown($acquisitionId, $request, $minSeq, $invoiceRef, null, $e);
        }

        // Step 3: Admit payment execution in Rust (enqueues pull-mode Host SPI task `dispatch_payment`).
        try {
            $admitResp = $this->execution->admitPaymentExecution(
                $sellerRef,
                $authorityEpoch,
                self::commandKey($acquisitionId, self::STEP_ADMIT),
                $acquisitionId,
                [
                    'acquisition_id' => $acquisitionId,
                    'execution_id' => $executionId,
                    'provider' => $this->config->defaultProvider,
                    'operation_ref' => $request->paymentReference,
                    'order_ref' => $request->orderRef,
                    'invoice_ref' => $invoiceRef,
                    'intent_ref' => 'intent:'.$request->paymentReference,
                    'amount_minor' => $request->amountMinor,
                    'currency' => $request->currency,
                ],
            );
            $minSeq = max($minSeq, self::extractJournalSeq($admitResp));
            $resolvedExecutionId = self::extractExecutionId($admitResp) ?? $executionId;
            $this->persistUpdate($acquisitionId, [
                'state' => 'admitted',
                'invoice_ref' => $invoiceRef,
                'execution_id' => $resolvedExecutionId,
                'min_required_seq' => $minSeq,
            ]);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException $e) {
            return $this->markUnknown($acquisitionId, $request, $minSeq, $invoiceRef, null, $e);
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
        $saga = $this->loadSaga($reference);
        $scope = $saga !== null
            ? ['seller_ref' => (string) $saga['seller_ref'], 'authority_epoch' => (int) $saga['authority_epoch']]
            : $this->resolveScope($reference);

        $live = $this->execution->paymentStatusLive($scope['seller_ref'], $reference, authorityEpoch: $scope['authority_epoch']);
        $rawStatus = (string) ($live['status'] ?? $live['receipt']['status'] ?? 'absent');
        if ($rawStatus === 'absent') {
            return null;
        }
        $mapped = match ($rawStatus) {
            'succeeded', 'captured' => 'captured',
            'failed', 'failed-terminal' => 'failed',
            'canceled', 'cancelled' => 'cancelled',
            'pending', 'admitted', 'dispatched', 'unknown', 'accepted-unknown' => 'pending',
            default => throw new DomainException("Unrecognized Billium-Rust payment status '{$rawStatus}'."),
        };
        $currency = (string) ($live['currency'] ?? $live['receipt']['currency'] ?? 'RUB');
        $capturedMinor = isset($live['captured_minor']) ? (int) $live['captured_minor'] : null;
        $confirmationUrl = $mapped === 'pending' && is_string($saga['confirmation_url'] ?? null)
            ? $saga['confirmation_url']
            : null;

        return new CheckoutPaymentStatus(
            status: $confirmationUrl !== null ? 'requires_action' : $mapped,
            billiumOperationRef: $reference,
            currency: $currency,
            capturedMinor: $capturedMinor,
            confirmationUrl: $confirmationUrl,
        );
    }

    public function initiateRefund(CheckoutRefundRequest $request): CheckoutRefundStatus
    {
        $saga = $this->loadSaga($request->paymentReference);
        $scope = $saga !== null
            ? ['seller_ref' => (string) $saga['seller_ref'], 'authority_epoch' => (int) $saga['authority_epoch']]
            : $this->resolveScope($request);

        $commandKey = self::commandKey($request->refundReference, 'refund_admit');
        $this->execution->admitPaymentExecution(
            $scope['seller_ref'],
            $scope['authority_epoch'],
            $commandKey,
            $request->paymentReference,
            [
                'operation_kind' => 'refund',
                'provider' => $this->config->defaultProvider,
                'execution_id' => 'exec:refund:'.$request->refundReference,
                'refund_ref' => $request->refundReference,
                'original_payment_ref' => $request->paymentReference,
                'freeze_token' => $request->freezeToken,
                'amount_minor' => $request->amountMinor,
                'currency' => $request->currency,
                'reason' => $request->reason,
                'requested_at' => $request->requestedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            ],
        );

        return new CheckoutRefundStatus('pending', $request->refundReference);
    }

    public function findRefundByReference(string $reference): ?CheckoutRefundStatus
    {
        $scope = $this->resolveScope($reference);
        $live = $this->execution->paymentStatusLive($scope['seller_ref'], $reference, authorityEpoch: $scope['authority_epoch']);
        $rawStatus = (string) ($live['status'] ?? $live['receipt']['status'] ?? 'absent');
        if ($rawStatus === 'absent') {
            return null;
        }

        return new CheckoutRefundStatus(
            match ($rawStatus) {
                'succeeded' => 'succeeded',
                'failed', 'failed-terminal', 'canceled', 'cancelled' => 'failed',
                'pending', 'admitted', 'dispatched', 'unknown', 'accepted-unknown' => 'pending',
                default => throw new DomainException("Unrecognized Billium-Rust refund status '{$rawStatus}'."),
            },
            $reference,
        );
    }

    public function issueB2bInvoice(CheckoutPaymentRequest $request): CheckoutPaymentStatus
    {
        $this->assertValidLines($request);
        $scope = $this->resolveScope($request);
        $sellerRef = $scope['seller_ref'];
        $authorityEpoch = $scope['authority_epoch'];
        $billingAccountRef = $scope['billing_account_ref'] ?? ($request->customerRef ?? 'account:'.$request->paymentReference);

        $acquisitionId = self::acquisitionIdFor($sellerRef, $request->paymentReference);
        $saga = $this->persistStep0(
            [
                'acquisition_id' => $acquisitionId,
                'seller_ref' => $sellerRef,
                'authority_epoch' => $authorityEpoch,
                'order_ref' => $request->orderRef,
                'payment_ref' => $request->paymentReference,
                'state' => 'requested',
                'version' => 1,
                'min_required_seq' => 0,
                'invoice_ref' => null,
                'execution_id' => null,
                'confirmation_url' => null,
            ],
            [
                'event_type' => 'billing.b2b_invoice.requested',
                'acquisition_id' => $acquisitionId,
                'seller_ref' => $sellerRef,
                'order_ref' => $request->orderRef,
                'payment_ref' => $request->paymentReference,
            ],
        );

        $acquisitionId = (string) $saga['acquisition_id'];
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
        $invoiceRef = 'invoice:'.$request->paymentReference;

        $this->assertOutsideDbTransaction();

        try {
            $resp = $this->receivables->issueInvoiceForObligation(
                $sellerRef,
                $authorityEpoch,
                self::commandKey($acquisitionId, self::STEP_INVOICE),
                $acquisitionId,
                [
                    'acquisition_id' => $acquisitionId,
                    'document_profile' => 'ru_b2b_school',
                    'closing_act' => true,
                    'billing_account_ref' => $billingAccountRef,
                    'customer_ref' => $request->customerRef,
                    'order_ref' => $request->orderRef,
                    'payment_ref' => $request->paymentReference,
                    'invoice_ref' => $invoiceRef,
                    'currency' => $request->currency,
                    'amount_minor' => $request->amountMinor,
                    'tax_minor' => $request->taxMinor,
                    'placed_at' => $request->placedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                    'lines' => $request->lines,
                ],
            );
            $minSeq = max($minSeq, self::extractJournalSeq($resp));
            $invoiceRef = self::extractInvoiceRef($resp) ?? $invoiceRef;
            $this->persistUpdate($acquisitionId, [
                'state' => 'invoiced',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
            ]);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException $e) {
            return $this->markUnknown($acquisitionId, $request, $minSeq, $invoiceRef, null, $e);
        }

        // Document PDF rendering runs asynchronously in PullHostSpiWorker (`render_document`).
        return new CheckoutPaymentStatus('pending', $invoiceRef, $request->currency);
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
        foreach (DB::getConnections() as $connection) {
            if ($connection->transactionLevel() !== 0) {
                throw new LogicException('Billium-Rust HTTP commands require Tx0 (Step 0 must commit first).');
            }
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
            return ($this->commitStep0)($sagaRow, $outboxEvent);
        }

        $db = DB::connection($this->config->connection);

        return $db->transaction(static function () use ($db, $sagaRow, $outboxEvent): array {
            $existing = $db->table('commerce.bil_acquisitions')
                ->where('payment_ref', $sagaRow['payment_ref'])
                ->first();
            if ($existing !== null) {
                return (array) $existing;
            }

            $db->table('commerce.bil_acquisitions')->insert([
                'acquisition_id' => $sagaRow['acquisition_id'],
                'seller_ref' => $sagaRow['seller_ref'],
                'authority_epoch' => $sagaRow['authority_epoch'],
                'order_ref' => $sagaRow['order_ref'],
                'payment_ref' => $sagaRow['payment_ref'],
                'state' => 'requested',
                'version' => 1,
                'min_required_seq' => 0,
            ]);

            if ($db->getSchemaBuilder()->hasTable('carrier_outbox')) {
                $now = now();
                $db->table('carrier_outbox')->insert([
                    'id' => Uuid::uuid4()->toString(),
                    'name' => $outboxEvent['event_type'],
                    'schema_version' => 1,
                    'owner_module' => 'Billing',
                    'actor_type' => 'system',
                    'actor_id' => null,
                    'payload' => json_encode($outboxEvent, JSON_THROW_ON_ERROR),
                    'occurred_at' => $now,
                    'status' => 'pending',
                    'attempts' => 0,
                    'next_attempt_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return $sagaRow;
        });
    }

    /** @param array<string, mixed> $fields */
    private function persistUpdate(string $acquisitionId, array $fields): void
    {
        if ($this->updateSaga !== null) {
            ($this->updateSaga)($acquisitionId, $fields);

            return;
        }

        $db = DB::connection($this->config->connection);
        $db->table('commerce.bil_acquisitions')
            ->where('acquisition_id', $acquisitionId)
            ->update($fields + [
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);
    }

    /** @return array<string, mixed>|null */
    private function loadSaga(string $paymentReference): ?array
    {
        if ($this->findSaga !== null) {
            return ($this->findSaga)($paymentReference);
        }

        $row = DB::connection($this->config->connection)
            ->table('commerce.bil_acquisitions')
            ->where('payment_ref', $paymentReference)
            ->first();

        return $row === null ? null : (array) $row;
    }

    private function markUnknown(
        string $acquisitionId,
        CheckoutPaymentRequest $request,
        int $minSeq,
        ?string $invoiceRef,
        ?string $executionId,
        \Throwable $cause,
    ): CheckoutPaymentStatus {
        // Any timeout, network failure, or ambiguous error on steps 1–3 MUST set state='unknown' (NEVER 'failed'!).
        $this->persistUpdate($acquisitionId, array_filter([
            'state' => 'unknown',
            'min_required_seq' => $minSeq,
            'invoice_ref' => $invoiceRef,
            'execution_id' => $executionId,
        ], static fn (mixed $v): bool => $v !== null) + ['state' => 'unknown', 'min_required_seq' => $minSeq]);

        return new CheckoutPaymentStatus(
            status: 'pending',
            billiumOperationRef: $request->paymentReference,
            currency: $request->currency,
            confirmationUrl: null,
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
}
