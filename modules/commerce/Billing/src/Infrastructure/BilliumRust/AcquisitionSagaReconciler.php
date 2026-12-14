<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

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
use LogicException;
use UnexpectedValueException;

/**
 * Reconciles stuck or `unknown` `commerce.bil_acquisitions` sagas against Billium-Rust.
 *
 * Uses `ReceiptRecoveryClient::findCommandReceipt()` and `listByCausation()` to determine
 * which steps committed in Rust, then drives forward with byte-identical payloads reconstructed
 * from the immutable Step-0 `replay_payload` (same command keys!) or compensates via
 * `reverseAllocation` / `issueCreditNote` / `adjustObligation` (S03 §2.2).
 *
 * Strictly honors `acquisition_kind` (`b2b_invoice` never advances to settlement/payment dispatch, B4),
 * short-circuits terminal sagas before network calls (M1), distinguishes deterministic 4xx rejections
 * from transient/ambiguous timeouts (B1), recovers refund `execution_id` from immutable replay data (M2),
 * and enforces seller-scoped CAS version + monotonic `min_required_seq` updates (M1, M2).
 */
final readonly class AcquisitionSagaReconciler
{
    /**
     * @param ?Closure(?string, int): list<array<string, mixed>> $loadStuck
     * @param ?Closure(string, string, int, array<string, mixed>, list<string>): ?array<string, mixed> $updateSaga
     */
    public function __construct(
        private ReceivablesClient $receivables,
        private ExecutionTaskClient $execution,
        private ReceiptRecoveryClient $recovery,
        private EdufyBilliumRustConfig $config,
        private ?Closure $loadStuck = null,
        private ?Closure $updateSaga = null,
        private ?ConnectionInterface $db = null,
    ) {}

    /** @return array{advanced: int, compensated: int, rejected: int, still_unknown: int, results: list<array<string, mixed>>} */
    public function reconcilePending(?string $sellerRef = null, ?int $limit = null): array
    {
        $sagas = $this->fetchStuck($sellerRef, $limit ?? $this->config->reconcileBatchLimit);
        $summary = ['advanced' => 0, 'compensated' => 0, 'rejected' => 0, 'still_unknown' => 0, 'results' => []];

        foreach ($sagas as $saga) {
            $result = $this->reconcileOne($saga);
            $summary['results'][] = $result;
            match ($result['outcome']) {
                'admitted', 'invoiced', 'dispatched', 'succeeded' => $summary['advanced']++,
                'compensated' => $summary['compensated']++,
                'failed' => $summary['rejected']++,
                default => $summary['still_unknown']++,
            };
        }

        return $summary;
    }

    /**
     * Recover a single acquisition saga by checking Rust command receipts and either
     * driving forward using the immutable `replay_payload` or compensating to `compensated`.
     *
     * @param array<string, mixed> $saga
     * @param array<string, mixed> $stepInputs Optional explicit overrides (`invoice`, `intent`, `admit`) for tests.
     * @return array<string, mixed>
     */
    public function reconcileOne(array $saga, bool $compensate = false, array $stepInputs = []): array
    {
        $acquisitionId = (string) $saga['acquisition_id'];
        $sellerRef = (string) $saga['seller_ref'];
        $authorityEpoch = (int) ($saga['authority_epoch'] ?? $this->config->authorityEpochFor($sellerRef));
        $acquisitionKind = (string) ($saga['acquisition_kind'] ?? BilliumRustPaymentFacade::KIND_ACQUIRING);
        $paymentRef = (string) $saga['payment_ref'];
        $version = (int) ($saga['version'] ?? 1);
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
        $invoiceRef = is_string($saga['invoice_ref'] ?? null) && $saga['invoice_ref'] !== '' ? $saga['invoice_ref'] : null;
        $executionId = is_string($saga['execution_id'] ?? null) && $saga['execution_id'] !== '' ? $saga['execution_id'] : null;
        $state = (string) ($saga['state'] ?? 'unknown');
        $replay = BilliumRustPaymentFacade::decodeReplayPayload($saga['replay_payload'] ?? []);

        // M1: Short-circuit terminal sagas BEFORE any network calls!
        if (in_array($state, BilliumRustPaymentFacade::TERMINAL_STATES, true)) {
            return [
                'acquisition_id' => $acquisitionId,
                'outcome' => $state,
                'invoice_ref' => $invoiceRef,
                'execution_id' => $executionId,
                'min_required_seq' => $minSeq,
            ];
        }

        // Already-admitted/dispatched sagas do not re-submit admission when not compensating.
        if (!$compensate && in_array($state, ['admitted', 'dispatched'], true)) {
            return [
                'acquisition_id' => $acquisitionId,
                'outcome' => $state,
                'invoice_ref' => $invoiceRef,
                'execution_id' => $executionId,
                'min_required_seq' => $minSeq,
            ];
        }

        // B4: An already-invoiced B2B invoice is complete — NEVER convert it into a payment dispatch!
        if (!$compensate && $acquisitionKind === BilliumRustPaymentFacade::KIND_B2B_INVOICE && $state === 'invoiced') {
            return [
                'acquisition_id' => $acquisitionId,
                'outcome' => 'invoiced',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
            ];
        }

        // Refunds only recover the refund admission step.
        if (!$compensate && $acquisitionKind === BilliumRustPaymentFacade::KIND_REFUND) {
            return $this->reconcileRefund($saga, $acquisitionId, $sellerRef, $authorityEpoch, $paymentRef, $version, $minSeq, $executionId, $replay, $stepInputs);
        }

        $invoiceKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_INVOICE);
        $intentKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_INTENT);
        $admitKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_ADMIT);

        try {
            $invoiceReceipt = $this->recovery->findCommandReceipt($sellerRef, $invoiceKey, $authorityEpoch);
            $intentReceipt = $acquisitionKind === BilliumRustPaymentFacade::KIND_ACQUIRING
                ? $this->recovery->findCommandReceipt($sellerRef, $intentKey, $authorityEpoch)
                : null;
            $admitReceipt = $acquisitionKind === BilliumRustPaymentFacade::KIND_ACQUIRING
                ? $this->recovery->findCommandReceipt($sellerRef, $admitKey, $authorityEpoch)
                : null;
            $causationReceipts = $this->recovery->listByCausation($sellerRef, $acquisitionId, $authorityEpoch);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException) {
            return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, $executionId);
        }

        foreach ([$invoiceReceipt, $intentReceipt, $admitReceipt, ...$causationReceipts] as $receipt) {
            if (is_array($receipt)) {
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($receipt));
            }
        }
        if (is_array($invoiceReceipt)) {
            $invoiceRef = BilliumRustPaymentFacade::extractInvoiceRef($invoiceReceipt)
                ?? $invoiceRef
                ?? (is_string($replay['invoice_ref'] ?? null) && $replay['invoice_ref'] !== '' ? $replay['invoice_ref'] : null)
                ?? BilliumRustPaymentFacade::invoiceRefFor($paymentRef);
        }
        if (is_array($admitReceipt)) {
            $executionId = BilliumRustPaymentFacade::extractExecutionId($admitReceipt)
                ?? $executionId
                ?? (is_string($replay['execution_id'] ?? null) && $replay['execution_id'] !== '' ? $replay['execution_id'] : null)
                ?? BilliumRustPaymentFacade::executionIdFor($acquisitionId, $paymentRef);
        }

        if ($compensate) {
            return $this->compensate($acquisitionId, $sellerRef, $authorityEpoch, $version, $minSeq, $invoiceRef, $causationReceipts, $invoiceReceipt, $replay);
        }

        // B4: B2B invoice recovery ONLY ensures Step 1 (issueInvoiceForObligation) and stops at `invoiced`!
        if ($acquisitionKind === BilliumRustPaymentFacade::KIND_B2B_INVOICE) {
            try {
                if ($invoiceReceipt === null) {
                    $invoiceInput = $stepInputs['invoice'] ?? $this->buildInvoiceInputFromReplay($replay);
                    $resp = $this->receivables->issueInvoiceForObligation(
                        $sellerRef,
                        $authorityEpoch,
                        $invoiceKey,
                        $acquisitionId,
                        $invoiceInput,
                    );
                    $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                    $invoiceRef = BilliumRustPaymentFacade::extractInvoiceRef($resp)
                        ?? $invoiceRef
                        ?? BilliumRustPaymentFacade::invoiceRefFor($paymentRef);
                }
            } catch (ProblemException $e) {
                if (BilliumRustPaymentFacade::isDeterministicRejection($e)) {
                    return $this->markRejected($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, null, $e->problemCode);
                }

                return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, null);
            } catch (ConnectionException|RequestException|UnexpectedValueException|DomainException) {
                return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, null);
            }

            $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                'state' => 'invoiced',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
            ]);
            $updated = $cas['row'];

            return [
                'acquisition_id' => $acquisitionId,
                'outcome' => (string) ($updated['state'] ?? 'invoiced'),
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => max($minSeq, (int) ($updated['min_required_seq'] ?? 0)),
            ];
        }

        // Forward recovery for acquiring sagas: replay missing steps using the EXACT immutable Step-0 replay_payload (M1).
        try {
            if ($invoiceReceipt === null) {
                $invoiceInput = $stepInputs['invoice'] ?? $this->buildInvoiceInputFromReplay($replay);
                $resp = $this->receivables->issueInvoiceForObligation(
                    $sellerRef,
                    $authorityEpoch,
                    $invoiceKey,
                    $acquisitionId,
                    $invoiceInput,
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $invoiceRef = BilliumRustPaymentFacade::extractInvoiceRef($resp)
                    ?? $invoiceRef
                    ?? BilliumRustPaymentFacade::invoiceRefFor($paymentRef);
                $invoiceReceipt = $resp;
            }

            if ($intentReceipt === null) {
                $intentInput = $stepInputs['intent'] ?? $this->buildIntentInputFromReplay($replay);
                $resp = $this->receivables->declareSettlementIntent(
                    $sellerRef,
                    $authorityEpoch,
                    $intentKey,
                    $acquisitionId,
                    $intentInput,
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
            }

            if ($admitReceipt === null) {
                $candidateExecId = $executionId
                    ?? (is_string($replay['execution_id'] ?? null) && $replay['execution_id'] !== '' ? $replay['execution_id'] : null)
                    ?? BilliumRustPaymentFacade::executionIdFor($acquisitionId, $paymentRef);
                $admitInput = $stepInputs['admit'] ?? $this->buildAdmitInputFromReplay($replay, $invoiceRef);
                $resp = $this->execution->admitPaymentExecution(
                    $sellerRef,
                    $authorityEpoch,
                    $admitKey,
                    $acquisitionId,
                    $admitInput,
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $executionId = BilliumRustPaymentFacade::extractExecutionId($resp) ?? $candidateExecId;
            }
        } catch (ProblemException $e) {
            if (BilliumRustPaymentFacade::isDeterministicRejection($e)) {
                // B1: Deterministic 4xx rejection MUST NOT spin forever in `unknown`!
                if ($invoiceReceipt !== null || $invoiceRef !== null) {
                    $comp = $this->compensate($acquisitionId, $sellerRef, $authorityEpoch, $version, $minSeq, $invoiceRef, $causationReceipts, $invoiceReceipt, $replay);
                    $comp['rejection_code'] = $e->problemCode;

                    return $comp;
                }

                return $this->markRejected($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, $executionId, $e->problemCode);
            }

            return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, $executionId);
        } catch (ConnectionException|RequestException|UnexpectedValueException|DomainException) {
            return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, $executionId);
        }

        $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
            'state' => 'admitted',
            'invoice_ref' => $invoiceRef,
            'execution_id' => $executionId,
            'min_required_seq' => $minSeq,
        ]);
        $updated = $cas['row'];

        return [
            'acquisition_id' => $acquisitionId,
            'outcome' => (string) ($updated['state'] ?? 'admitted'),
            'invoice_ref' => $invoiceRef,
            'execution_id' => $executionId,
            'min_required_seq' => max($minSeq, (int) ($updated['min_required_seq'] ?? 0)),
        ];
    }

    /**
     * M2: Recover refund sagas, ALWAYS restoring `execution_id` from immutable `replay_payload`
     * when the Rust admission receipt only carries `task_id` and `journal_seq`.
     *
     * @param array<string, mixed> $saga
     * @param array<string, mixed> $replay
     * @param array<string, mixed> $stepInputs
     * @return array<string, mixed>
     */
    private function reconcileRefund(
        array $saga,
        string $acquisitionId,
        string $sellerRef,
        int $authorityEpoch,
        string $paymentRef,
        int $version,
        int $minSeq,
        ?string $executionId,
        array $replay,
        array $stepInputs,
    ): array {
        $replayExecutionId = is_string($replay['execution_id'] ?? null) && $replay['execution_id'] !== ''
            ? $replay['execution_id']
            : null;
        $fallbackExecutionId = $executionId
            ?? $replayExecutionId
            ?? BilliumRustPaymentFacade::refundExecutionIdFor($acquisitionId, $paymentRef);

        $refundKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_REFUND_ADMIT);
        try {
            $refundReceipt = $this->recovery->findCommandReceipt($sellerRef, $refundKey, $authorityEpoch);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException) {
            return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, null, $executionId);
        }

        if (is_array($refundReceipt)) {
            $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($refundReceipt));
            $executionId = BilliumRustPaymentFacade::extractExecutionId($refundReceipt) ?? $fallbackExecutionId;
        } else {
            try {
                $admitInput = $stepInputs['admit'] ?? $this->buildAdmitInputFromReplay($replay, null);
                $resp = $this->execution->admitPaymentExecution(
                    $sellerRef,
                    $authorityEpoch,
                    $refundKey,
                    $acquisitionId,
                    $admitInput,
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $executionId = BilliumRustPaymentFacade::extractExecutionId($resp) ?? $fallbackExecutionId;
            } catch (ProblemException $e) {
                if (BilliumRustPaymentFacade::isDeterministicRejection($e)) {
                    return $this->markRejected($acquisitionId, $sellerRef, $version, $minSeq, null, $executionId, $e->problemCode);
                }

                return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, null, $executionId);
            } catch (ConnectionException|RequestException|UnexpectedValueException|DomainException) {
                return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, null, $executionId);
            }
        }

        $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
            'state' => 'admitted',
            'execution_id' => $executionId,
            'min_required_seq' => $minSeq,
        ]);
        $updated = $cas['row'];

        return [
            'acquisition_id' => $acquisitionId,
            'outcome' => (string) ($updated['state'] ?? 'admitted'),
            'execution_id' => $executionId,
            'min_required_seq' => max($minSeq, (int) ($updated['min_required_seq'] ?? 0)),
        ];
    }

    /**
     * @param list<array<string, mixed>> $causationReceipts
     * @param array<string, mixed>|null $invoiceReceipt
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    private function compensate(
        string $acquisitionId,
        string $sellerRef,
        int $authorityEpoch,
        int $version,
        int $minSeq,
        ?string $invoiceRef,
        array $causationReceipts,
        ?array $invoiceReceipt,
        array $replay,
    ): array {
        $allocationRef = null;
        $legacyDigest = null;
        $obligationRef = is_string($replay['obligation_ref'] ?? null) ? $replay['obligation_ref'] : null;

        foreach ($causationReceipts as $receipt) {
            if (!is_array($receipt)) {
                continue;
            }
            $allocationRef ??= self::stringField($receipt, ['allocation_ref', 'allocationRef', 'originalEntryRef']);
            $legacyDigest ??= self::stringField($receipt, ['legacy_digest', 'opaque_digest', 'opaqueDigest']);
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
                    BilliumRustPaymentFacade::buildReverseAllocationInput($replay, $allocationRef, $legacyDigest),
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $actions[] = 'reverseAllocation';
            }

            if ($invoiceRef !== null || $invoiceReceipt !== null) {
                $targetInvoiceRef = $invoiceRef ?? (string) ($replay['invoice_ref'] ?? '');
                $resp = $this->receivables->issueCreditNote(
                    $sellerRef,
                    $authorityEpoch,
                    BilliumRustPaymentFacade::commandKey($acquisitionId, 'compensate:credit_note'),
                    $acquisitionId,
                    BilliumRustPaymentFacade::buildIssueCreditNoteInput($replay, $targetInvoiceRef),
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $actions[] = 'issueCreditNote';
            } elseif ($obligationRef !== null) {
                $resp = $this->receivables->adjustObligation(
                    $sellerRef,
                    $authorityEpoch,
                    BilliumRustPaymentFacade::commandKey($acquisitionId, 'compensate:adjust_obligation'),
                    $acquisitionId,
                    BilliumRustPaymentFacade::buildAdjustObligationInput($replay, $obligationRef),
                );
                $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                $actions[] = 'adjustObligation';
            }
        } catch (ProblemException $e) {
            if (BilliumRustPaymentFacade::isDeterministicRejection($e)) {
                return $this->markRejected($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, null, $e->problemCode);
            }

            return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, null);
        } catch (ConnectionException|RequestException|UnexpectedValueException|DomainException) {
            return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, null);
        }

        $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
            'state' => 'compensated',
            'min_required_seq' => $minSeq,
        ]);
        $updated = $cas['row'];

        return [
            'acquisition_id' => $acquisitionId,
            'outcome' => (string) ($updated['state'] ?? 'compensated'),
            'actions' => $actions,
            'min_required_seq' => max($minSeq, (int) ($updated['min_required_seq'] ?? 0)),
        ];
    }

    /**
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    private function buildInvoiceInputFromReplay(array $replay): array
    {
        if ($replay === []) {
            throw new DomainException('Immutable replay_payload is required to replay issueInvoiceForObligation.');
        }

        return BilliumRustPaymentFacade::buildIssueInvoiceForObligationInput($replay);
    }

    /**
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    private function buildIntentInputFromReplay(array $replay): array
    {
        if ($replay === []) {
            throw new DomainException('Immutable replay_payload is required to replay declareSettlementIntent.');
        }

        return BilliumRustPaymentFacade::buildDeclareSettlementIntentInput($replay);
    }

    /**
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    private function buildAdmitInputFromReplay(array $replay, ?string $invoiceRef): array
    {
        if ($replay === []) {
            throw new DomainException('Immutable replay_payload is required to replay admitPaymentExecution.');
        }

        return BilliumRustPaymentFacade::buildAdmitPaymentExecutionInput($replay, $invoiceRef);
    }

    /** @return array<string, mixed> */
    private function stayUnknown(
        string $acquisitionId,
        string $sellerRef,
        int $expectedVersion,
        int $minSeq,
        ?string $invoiceRef,
        ?string $executionId,
    ): array {
        $update = ['state' => 'unknown', 'min_required_seq' => $minSeq];
        if ($invoiceRef !== null) {
            $update['invoice_ref'] = $invoiceRef;
        }
        if ($executionId !== null) {
            $update['execution_id'] = $executionId;
        }
        $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $expectedVersion, $update);
        $updated = $cas['row'];

        return [
            'acquisition_id' => $acquisitionId,
            'outcome' => (string) ($updated['state'] ?? 'unknown'),
            'min_required_seq' => max($minSeq, (int) ($updated['min_required_seq'] ?? 0)),
        ];
    }

    /** @return array<string, mixed> */
    private function markRejected(
        string $acquisitionId,
        string $sellerRef,
        int $expectedVersion,
        int $minSeq,
        ?string $invoiceRef,
        ?string $executionId,
        string $problemCode,
    ): array {
        $update = ['state' => 'failed', 'min_required_seq' => $minSeq];
        if ($invoiceRef !== null) {
            $update['invoice_ref'] = $invoiceRef;
        }
        if ($executionId !== null) {
            $update['execution_id'] = $executionId;
        }
        $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $expectedVersion, $update);
        $updated = $cas['row'];

        return [
            'acquisition_id' => $acquisitionId,
            'outcome' => (string) ($updated['state'] ?? 'failed'),
            'rejection_code' => $problemCode,
            'min_required_seq' => max($minSeq, (int) ($updated['min_required_seq'] ?? 0)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function fetchStuck(?string $sellerRef, int $limit): array
    {
        if ($this->loadStuck !== null) {
            return ($this->loadStuck)($sellerRef, $limit);
        }

        $db = $this->connection();
        $table = $this->acquisitionsTable($db);
        $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-'.$this->config->reconcileStaleAfterSeconds.' seconds')
            ->format('Y-m-d H:i:s.uP');

        // B4: Never select invoiced `b2b_invoice` rows as stuck! Only `unknown` rows,
        // stale non-terminal `acquiring` rows, or stale `requested` b2b_invoice/refund rows.
        $query = $db->table($table)
            ->where(static function ($q) use ($cutoff): void {
                $q->where('state', 'unknown')
                    ->orWhere(static function ($acquiring) use ($cutoff): void {
                        $acquiring->where('acquisition_kind', BilliumRustPaymentFacade::KIND_ACQUIRING)
                            ->whereIn('state', ['requested', 'invoiced', 'intent_declared'])
                            ->where('updated_at', '<=', $cutoff);
                    })
                    ->orWhere(static function ($other) use ($cutoff): void {
                        $other->whereIn('acquisition_kind', [
                            BilliumRustPaymentFacade::KIND_B2B_INVOICE,
                            BilliumRustPaymentFacade::KIND_REFUND,
                        ])
                            ->where('state', 'requested')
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

    /**
     * Seller-scoped CAS update with monotonic `min_required_seq` (M1, M2).
     *
     * @param array<string, mixed> $fields
     * @return array{applied: bool, row: array<string, mixed>}
     */
    private function persistCasUpdate(
        string $acquisitionId,
        string $sellerRef,
        int $expectedVersion,
        array $fields,
    ): array {
        $targetState = (string) ($fields['state'] ?? '');
        $allowedFrom = BilliumRustPaymentFacade::ALLOWED_TRANSITIONS[$targetState]
            ?? throw new LogicException("Unsupported saga target state '{$targetState}'.");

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
        $maxFn = $this->isSqlite($db) ? 'MAX' : 'GREATEST';
        $minSeq = max(0, (int) ($fields['min_required_seq'] ?? 0));
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');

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

        return [
            'applied' => $affected === 1,
            'row' => $reloaded !== null
                ? (array) $reloaded
                : ($fields + ['acquisition_id' => $acquisitionId, 'seller_ref' => $sellerRef, 'version' => $expectedVersion]),
        ];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db ?? DB::connection($this->config->connection);
    }

    private function acquisitionsTable(ConnectionInterface $db): string
    {
        return $this->isSqlite($db) ? 'bil_acquisitions' : 'commerce.bil_acquisitions';
    }

    private function isSqlite(ConnectionInterface $db): bool
    {
        return method_exists($db, 'getDriverName') && $db->getDriverName() === 'sqlite';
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
