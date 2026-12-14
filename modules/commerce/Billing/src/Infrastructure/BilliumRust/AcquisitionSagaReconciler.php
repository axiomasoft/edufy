<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ProblemException;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Reconciles stuck or `unknown` `commerce.bil_acquisitions` sagas against Billium-Rust.
 *
 * Uses `ReceiptRecoveryClient::findCommandReceipt()` and `listByCausation()` to determine
 * which steps committed in Rust, then drives forward with identical deterministic command keys
 * or compensates via `reverseAllocation` / `issueCreditNote` / `adjustObligation` (S03 §2.2).
 */
final readonly class AcquisitionSagaReconciler
{
    /**
     * @param ?Closure(?string, int): list<array<string, mixed>> $loadStuck
     * @param ?Closure(string, array<string, mixed>): void $updateSaga
     */
    public function __construct(
        private ReceivablesClient $receivables,
        private ExecutionTaskClient $execution,
        private ReceiptRecoveryClient $recovery,
        private EdufyBilliumRustConfig $config,
        private ?Closure $loadStuck = null,
        private ?Closure $updateSaga = null,
    ) {}

    /** @return array{advanced: int, compensated: int, still_unknown: int, results: list<array<string, mixed>>} */
    public function reconcilePending(?string $sellerRef = null, ?int $limit = null): array
    {
        $sagas = $this->fetchStuck($sellerRef, $limit ?? $this->config->reconcileBatchLimit);
        $summary = ['advanced' => 0, 'compensated' => 0, 'still_unknown' => 0, 'results' => []];

        foreach ($sagas as $saga) {
            $result = $this->reconcileOne($saga);
            $summary['results'][] = $result;
            match ($result['outcome']) {
                'admitted' => $summary['advanced']++,
                'compensated' => $summary['compensated']++,
                default => $summary['still_unknown']++,
            };
        }

        return $summary;
    }

    /**
     * Recover a single acquisition saga by checking Rust command receipts and either
     * driving forward to `admitted` or compensating to `compensated`.
     *
     * @param array<string, mixed> $saga
     * @param array<string, mixed> $stepInputs Optional step payloads (`invoice`, `intent`, `admit`) for forward completion.
     * @return array<string, mixed>
     */
    public function reconcileOne(array $saga, bool $compensate = false, array $stepInputs = []): array
    {
        $acquisitionId = (string) $saga['acquisition_id'];
        $sellerRef = (string) $saga['seller_ref'];
        $authorityEpoch = (int) ($saga['authority_epoch'] ?? $this->config->authorityEpochFor($sellerRef));
        $paymentRef = (string) $saga['payment_ref'];
        $orderRef = (string) ($saga['order_ref'] ?? '');
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
        $invoiceRef = is_string($saga['invoice_ref'] ?? null) ? $saga['invoice_ref'] : null;
        $executionId = is_string($saga['execution_id'] ?? null) ? $saga['execution_id'] : null;

        $invoiceKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_INVOICE);
        $intentKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_INTENT);
        $admitKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_ADMIT);

        try {
            $invoiceReceipt = $this->recovery->findCommandReceipt($sellerRef, $invoiceKey, $authorityEpoch);
            $intentReceipt = $this->recovery->findCommandReceipt($sellerRef, $intentKey, $authorityEpoch);
            $admitReceipt = $this->recovery->findCommandReceipt($sellerRef, $admitKey, $authorityEpoch);
            $causationReceipts = $this->recovery->listByCausation($sellerRef, $acquisitionId, $authorityEpoch);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException) {
            return $this->stayUnknown($acquisitionId, $minSeq, $invoiceRef, $executionId);
        }

        foreach ([$invoiceReceipt, $intentReceipt, $admitReceipt, ...$causationReceipts] as $receipt) {
            if (is_array($receipt)) {
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($receipt));
            }
        }
        if (is_array($invoiceReceipt)) {
            $invoiceRef = BilliumRustPaymentFacade::extractInvoiceRef($invoiceReceipt) ?? $invoiceRef ?? 'invoice:'.$paymentRef;
        }
        if (is_array($admitReceipt)) {
            $executionId = BilliumRustPaymentFacade::extractExecutionId($admitReceipt)
                ?? $executionId
                ?? BilliumRustPaymentFacade::executionIdFor($acquisitionId, $paymentRef);
        }

        if ($compensate) {
            return $this->compensate($acquisitionId, $sellerRef, $authorityEpoch, $minSeq, $invoiceRef, $causationReceipts, $invoiceReceipt);
        }

        // Forward recovery: skip already-committed Rust steps and replay missing steps with identical command keys.
        try {
            if ($invoiceReceipt === null) {
                $resp = $this->receivables->issueInvoiceForObligation(
                    $sellerRef,
                    $authorityEpoch,
                    $invoiceKey,
                    $acquisitionId,
                    $stepInputs['invoice'] ?? [
                        'acquisition_id' => $acquisitionId,
                        'order_ref' => $orderRef,
                        'payment_ref' => $paymentRef,
                        'invoice_ref' => $invoiceRef ?? 'invoice:'.$paymentRef,
                    ],
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $invoiceRef = BilliumRustPaymentFacade::extractInvoiceRef($resp) ?? $invoiceRef ?? 'invoice:'.$paymentRef;
            }

            if ($intentReceipt === null) {
                $resp = $this->receivables->declareSettlementIntent(
                    $sellerRef,
                    $authorityEpoch,
                    $intentKey,
                    $acquisitionId,
                    $stepInputs['intent'] ?? [
                        'acquisition_id' => $acquisitionId,
                        'intent_ref' => 'intent:'.$paymentRef,
                        'invoice_ref' => $invoiceRef ?? 'invoice:'.$paymentRef,
                    ],
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
            }

            if ($admitReceipt === null) {
                $candidateExecId = $executionId ?? BilliumRustPaymentFacade::executionIdFor($acquisitionId, $paymentRef);
                $resp = $this->execution->admitPaymentExecution(
                    $sellerRef,
                    $authorityEpoch,
                    $admitKey,
                    $acquisitionId,
                    $stepInputs['admit'] ?? [
                        'acquisition_id' => $acquisitionId,
                        'execution_id' => $candidateExecId,
                        'provider' => $this->config->defaultProvider,
                        'operation_ref' => $paymentRef,
                        'order_ref' => $orderRef,
                        'invoice_ref' => $invoiceRef ?? 'invoice:'.$paymentRef,
                        'intent_ref' => 'intent:'.$paymentRef,
                    ],
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $executionId = BilliumRustPaymentFacade::extractExecutionId($resp) ?? $candidateExecId;
            }
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException) {
            return $this->stayUnknown($acquisitionId, $minSeq, $invoiceRef, $executionId);
        }

        $this->persistUpdate($acquisitionId, [
            'state' => 'admitted',
            'invoice_ref' => $invoiceRef,
            'execution_id' => $executionId,
            'min_required_seq' => $minSeq,
        ]);

        return [
            'acquisition_id' => $acquisitionId,
            'outcome' => 'admitted',
            'invoice_ref' => $invoiceRef,
            'execution_id' => $executionId,
            'min_required_seq' => $minSeq,
        ];
    }

    /**
     * @param list<array<string, mixed>> $causationReceipts
     * @param array<string, mixed>|null $invoiceReceipt
     * @return array<string, mixed>
     */
    private function compensate(
        string $acquisitionId,
        string $sellerRef,
        int $authorityEpoch,
        int $minSeq,
        ?string $invoiceRef,
        array $causationReceipts,
        ?array $invoiceReceipt,
    ): array {
        $allocationRef = null;
        $obligationRef = null;
        foreach ($causationReceipts as $receipt) {
            if (!is_array($receipt)) {
                continue;
            }
            $allocationRef ??= self::stringField($receipt, ['allocation_ref', 'allocationRef']);
            $obligationRef ??= self::stringField($receipt, ['obligation_ref', 'obligationRef']);
            $invoiceRef ??= BilliumRustPaymentFacade::extractInvoiceRef($receipt);
        }

        $actions = [];
        try {
            if ($allocationRef !== null) {
                $resp = $this->receivables->reverseAllocation(
                    $sellerRef,
                    $authorityEpoch,
                    BilliumRustPaymentFacade::commandKey($acquisitionId, 'compensate:reverse_allocation'),
                    $acquisitionId,
                    ['allocation_ref' => $allocationRef, 'reason' => 'acquisition_saga_compensation'],
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $actions[] = 'reverseAllocation';
            }

            if ($invoiceRef !== null || $invoiceReceipt !== null) {
                $resp = $this->receivables->issueCreditNote(
                    $sellerRef,
                    $authorityEpoch,
                    BilliumRustPaymentFacade::commandKey($acquisitionId, 'compensate:credit_note'),
                    $acquisitionId,
                    ['invoice_ref' => $invoiceRef, 'reason' => 'acquisition_saga_compensation'],
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $actions[] = 'issueCreditNote';
            } elseif ($obligationRef !== null) {
                $resp = $this->receivables->adjustObligation(
                    $sellerRef,
                    $authorityEpoch,
                    BilliumRustPaymentFacade::commandKey($acquisitionId, 'compensate:adjust_obligation'),
                    $acquisitionId,
                    ['obligation_ref' => $obligationRef, 'target_minor' => 0, 'reason' => 'acquisition_saga_compensation'],
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $actions[] = 'adjustObligation';
            }
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException) {
            return $this->stayUnknown($acquisitionId, $minSeq, $invoiceRef, null);
        }

        $this->persistUpdate($acquisitionId, [
            'state' => 'compensated',
            'min_required_seq' => $minSeq,
        ]);

        return [
            'acquisition_id' => $acquisitionId,
            'outcome' => 'compensated',
            'actions' => $actions,
            'min_required_seq' => $minSeq,
        ];
    }

    /** @return array<string, mixed> */
    private function stayUnknown(string $acquisitionId, int $minSeq, ?string $invoiceRef, ?string $executionId): array
    {
        $update = ['state' => 'unknown', 'min_required_seq' => $minSeq];
        if ($invoiceRef !== null) {
            $update['invoice_ref'] = $invoiceRef;
        }
        if ($executionId !== null) {
            $update['execution_id'] = $executionId;
        }
        $this->persistUpdate($acquisitionId, $update);

        return [
            'acquisition_id' => $acquisitionId,
            'outcome' => 'unknown',
            'min_required_seq' => $minSeq,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function fetchStuck(?string $sellerRef, int $limit): array
    {
        if ($this->loadStuck !== null) {
            return ($this->loadStuck)($sellerRef, $limit);
        }

        $cutoff = now()->subSeconds($this->config->reconcileStaleAfterSeconds);
        $query = DB::connection($this->config->connection)
            ->table('commerce.bil_acquisitions')
            ->where(static function ($q) use ($cutoff): void {
                $q->where('state', 'unknown')
                    ->orWhere(static function ($nested) use ($cutoff): void {
                        $nested->whereIn('state', ['requested', 'invoiced', 'intent_declared'])
                            ->where('updated_at', '<=', $cutoff);
                    });
            })
            ->orderBy('updated_at')
            ->limit($limit);

        if ($sellerRef !== null && $sellerRef !== '') {
            $query->where('seller_ref', $sellerRef);
        }

        return array_map(static fn (object $row): array => (array) $row, $query->get()->all());
    }

    /** @param array<string, mixed> $fields */
    private function persistUpdate(string $acquisitionId, array $fields): void
    {
        if ($this->updateSaga !== null) {
            ($this->updateSaga)($acquisitionId, $fields);

            return;
        }

        DB::connection($this->config->connection)
            ->table('commerce.bil_acquisitions')
            ->where('acquisition_id', $acquisitionId)
            ->update($fields + [
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);
    }

    /**
     * @param array<string, mixed> $source
     * @param list<string> $keys
     */
    private static function stringField(array $source, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $source[$key] ?? $source['receipt'][$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
