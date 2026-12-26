<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Money;
use Billium\Execution\Contracts\ProviderAbsenceVerifier;
use Billium\Execution\Data\AbsenceCertificate;
use Billium\Execution\Data\AttemptRecord;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\FrozenBinding;
use Billium\Execution\Data\OperationRecord;
use Billium\Execution\Data\ProviderLookupResult;
use Billium\Execution\Data\VerifiedAbsence;
use Billium\Execution\Enums\AttemptState;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Enums\ProviderLookupState;
use Billium\Execution\Enums\QualificationMode;
use Billium\Execution\Internal\Authority\AuthorityClaims;
use Billium\Execution\Internal\Storage\ExecutionCodec;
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
     * @param  ?Closure(?string, int): list<array<string, mixed>>  $loadStuck
     * @param  ?Closure(string, string, int, array<string, mixed>, list<string>): ?array<string, mixed>  $updateSaga
     */
    public function __construct(
        private ReceivablesClient $receivables,
        private ExecutionTaskClient $execution,
        private ReceiptRecoveryClient $recovery,
        private EdufyBilliumRustConfig $config,
        private ?Closure $loadStuck = null,
        private ?Closure $updateSaga = null,
        private ?ConnectionInterface $db = null,
        private ?EdufyMerchantCredentials $credentials = null,
        private ?ProviderAbsenceVerifier $absenceVerifier = null,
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
     * @param  array<string, mixed>  $saga
     * @param  array<string, mixed>  $stepInputs  Optional explicit overrides (`invoice`, `intent`, `admit`) for tests.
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

        $hasLocalCompensationIntent = is_array($replay['compensation_intent'] ?? null);

        // B3: An active/unresolved dispatch claim or recorded provider execution owns the acquisition.
        // Reject/defer compensation until ambiguous provider execution is explicitly resolved via
        // `resolveAmbiguousDispatchOwnership()`, preventing credit-note issuance against in-flight PSP egress!
        if ($this->hasUnresolvedDispatchOwnership($state, $saga, $replay)) {
            $result = [
                'acquisition_id' => $acquisitionId,
                'outcome' => $state,
                'invoice_ref' => $invoiceRef,
                'execution_id' => $executionId,
                'min_required_seq' => $minSeq,
            ];
            if ($compensate || $hasLocalCompensationIntent) {
                $result['compensation_deferred'] = true;
                $result['deferral_reason'] = 'unresolved_dispatch_claim';
            }

            return $result;
        }

        // Already-admitted/dispatched sagas do not re-submit admission when not compensating.
        if (! $compensate && ! $hasLocalCompensationIntent && in_array($state, ['admitted', 'dispatched'], true)) {
            return [
                'acquisition_id' => $acquisitionId,
                'outcome' => $state,
                'invoice_ref' => $invoiceRef,
                'execution_id' => $executionId,
                'min_required_seq' => $minSeq,
            ];
        }

        // B4: An already-invoiced B2B invoice is complete — NEVER convert it into a payment dispatch!
        if (! $compensate && ! $hasLocalCompensationIntent && $acquisitionKind === BilliumRustPaymentFacade::KIND_B2B_INVOICE && $state === 'invoiced') {
            return [
                'acquisition_id' => $acquisitionId,
                'outcome' => 'invoiced',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
            ];
        }

        // Refunds only recover the refund admission step.
        if (! $compensate && ! $hasLocalCompensationIntent && $acquisitionKind === BilliumRustPaymentFacade::KIND_REFUND) {
            return $this->reconcileRefund($saga, $acquisitionId, $sellerRef, $authorityEpoch, $paymentRef, $version, $minSeq, $executionId, $replay, $stepInputs);
        }

        $invoiceKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_INVOICE);
        $intentKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_INTENT);
        $admitKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_ADMIT);
        $creditNoteKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_COMPENSATE_CREDIT_NOTE);
        $reverseAllocKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_COMPENSATE_REVERSE_ALLOCATION);
        $adjustObligKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_COMPENSATE_ADJUST_OBLIGATION);

        try {
            $invoiceReceipt = $this->recovery->findCommandReceipt($sellerRef, $invoiceKey, $authorityEpoch);
            $intentReceipt = $acquisitionKind === BilliumRustPaymentFacade::KIND_ACQUIRING
                ? $this->recovery->findCommandReceipt($sellerRef, $intentKey, $authorityEpoch)
                : null;
            $admitReceipt = $acquisitionKind === BilliumRustPaymentFacade::KIND_ACQUIRING
                ? $this->recovery->findCommandReceipt($sellerRef, $admitKey, $authorityEpoch)
                : null;
            // B3: Always check deterministic compensation command receipts BEFORE any forward recovery!
            $creditNoteReceipt = $this->recovery->findCommandReceipt($sellerRef, $creditNoteKey, $authorityEpoch);
            $reverseAllocReceipt = $this->recovery->findCommandReceipt($sellerRef, $reverseAllocKey, $authorityEpoch);
            $adjustObligReceipt = $this->recovery->findCommandReceipt($sellerRef, $adjustObligKey, $authorityEpoch);
            $causationReceipts = $this->recovery->listByCausation($sellerRef, $acquisitionId, $authorityEpoch);
        } catch (ConnectionException|RequestException|UnexpectedValueException|ProblemException) {
            return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, $executionId);
        }

        foreach ([$invoiceReceipt, $intentReceipt, $admitReceipt, $creditNoteReceipt, $reverseAllocReceipt, $adjustObligReceipt, ...$causationReceipts] as $receipt) {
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

        $causationCompensation = $this->detectCompensationInCausation($causationReceipts);
        $hasRemoteCompensation = $creditNoteReceipt !== null
            || $reverseAllocReceipt !== null
            || $adjustObligReceipt !== null
            || $causationCompensation['any'];

        // B3: Once compensation has started locally OR any remote compensation receipt exists,
        // STRICTLY PROHIBIT forward admission and finish compensation recovery instead!
        if ($compensate || $hasLocalCompensationIntent || $hasRemoteCompensation) {
            return $this->compensate(
                acquisitionId: $acquisitionId,
                sellerRef: $sellerRef,
                authorityEpoch: $authorityEpoch,
                version: $version,
                minSeq: $minSeq,
                invoiceRef: $invoiceRef,
                causationReceipts: $causationReceipts,
                invoiceReceipt: $invoiceReceipt,
                replay: $replay,
                existingCreditNoteReceipt: $creditNoteReceipt,
                existingReverseAllocationReceipt: $reverseAllocReceipt,
                existingAdjustObligationReceipt: $adjustObligReceipt,
                causationCompensation: $causationCompensation,
            );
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

        // Forward recovery for acquiring sagas: replay missing steps using the EXACT immutable Step-0 replay_payload
        // with seller-scoped CAS transition barriers between EVERY step so a competing terminal/compensation
        // transition immediately halts further remote commands (M1).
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

            // M1: Claim intermediate `invoiced` transition via CAS before submitting Step 2 (`declareSettlementIntent`).
            if ($intentReceipt === null) {
                $expectedNextVersion = $version + 1;
                $invoicedCas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                    'state' => 'invoiced',
                    'invoice_ref' => $invoiceRef,
                    'min_required_seq' => $minSeq,
                ]);
                if ($this->shouldAbortForwardAfterCas($invoicedCas, 'invoiced', $expectedNextVersion)) {
                    return $this->outcomeFromRow($acquisitionId, $invoicedCas['row'], $minSeq, $invoiceRef, $executionId);
                }
                $version = $expectedNextVersion;
                $minSeq = max($minSeq, (int) ($invoicedCas['row']['min_required_seq'] ?? 0));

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

            // M1: Claim intermediate `intent_declared` transition via CAS before submitting Step 3 (`dispatchPayment`).
            if ($admitReceipt === null) {
                $expectedNextVersion = $version + 1;
                $intentCas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                    'state' => 'intent_declared',
                    'invoice_ref' => $invoiceRef,
                    'min_required_seq' => $minSeq,
                ]);
                if ($this->shouldAbortForwardAfterCas($intentCas, 'intent_declared', $expectedNextVersion)) {
                    return $this->outcomeFromRow($acquisitionId, $intentCas['row'], $minSeq, $invoiceRef, $executionId);
                }
                $version = $expectedNextVersion;
                $minSeq = max($minSeq, (int) ($intentCas['row']['min_required_seq'] ?? 0));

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
                // B1 & B3: Deterministic 4xx rejection MUST NOT spin forever in `unknown`!
                if ($invoiceReceipt !== null || $invoiceRef !== null) {
                    $comp = $this->compensate(
                        acquisitionId: $acquisitionId,
                        sellerRef: $sellerRef,
                        authorityEpoch: $authorityEpoch,
                        version: $version,
                        minSeq: $minSeq,
                        invoiceRef: $invoiceRef,
                        causationReceipts: $causationReceipts,
                        invoiceReceipt: $invoiceReceipt,
                        replay: $replay,
                        existingCreditNoteReceipt: $creditNoteReceipt,
                        existingReverseAllocationReceipt: $reverseAllocReceipt,
                        existingAdjustObligationReceipt: $adjustObligReceipt,
                        causationCompensation: $causationCompensation,
                    );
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
     * @param  array<string, mixed>  $saga
     * @param  array<string, mixed>  $replay
     * @param  array<string, mixed>  $stepInputs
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
     * B1, B3 & M1: Persist compensation intent via CAS before sending any missing compensation command,
     * reuse already-committed remote compensation receipts (e.g., lost credit-note response), and retain
     * recoverable `compensation_evidence` if compensation fails.
     *
     * @param  list<array<string, mixed>>  $causationReceipts
     * @param  array<string, mixed>|null  $invoiceReceipt
     * @param  array<string, mixed>  $replay
     * @param  array<string, mixed>|null  $existingCreditNoteReceipt
     * @param  array<string, mixed>|null  $existingReverseAllocationReceipt
     * @param  array<string, mixed>|null  $existingAdjustObligationReceipt
     * @param  array{any: bool, credit_note: bool, reverse_allocation: bool, adjust_obligation: bool}  $causationCompensation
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
        ?array $existingCreditNoteReceipt = null,
        ?array $existingReverseAllocationReceipt = null,
        ?array $existingAdjustObligationReceipt = null,
        array $causationCompensation = ['any' => false, 'credit_note' => false, 'reverse_allocation' => false, 'adjust_obligation' => false],
    ): array {
        $allocationRef = null;
        $legacyDigest = null;
        $obligationRef = is_string($replay['obligation_ref'] ?? null) ? $replay['obligation_ref'] : null;

        foreach ($causationReceipts as $receipt) {
            if (! is_array($receipt)) {
                continue;
            }
            $allocationRef ??= self::stringField($receipt, ['allocation_ref', 'allocationRef', 'originalEntryRef']);
            $legacyDigest ??= self::stringField($receipt, ['legacy_digest', 'opaque_digest', 'opaqueDigest']);
            $obligationRef ??= self::stringField($receipt, ['obligation_ref', 'obligationRef']);
            $invoiceRef ??= BilliumRustPaymentFacade::extractInvoiceRef($receipt);
        }

        $reverseAllocKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_COMPENSATE_REVERSE_ALLOCATION);
        $creditNoteKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_COMPENSATE_CREDIT_NOTE);
        $adjustObligKey = BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_COMPENSATE_ADJUST_OBLIGATION);

        $creditNoteDone = $existingCreditNoteReceipt !== null || $causationCompensation['credit_note'];
        $reverseAllocDone = $existingReverseAllocationReceipt !== null || $causationCompensation['reverse_allocation'];
        $adjustObligDone = $existingAdjustObligationReceipt !== null || $causationCompensation['adjust_obligation'];

        $needsRemoteWork = ($allocationRef !== null && ! $reverseAllocDone)
            || (($invoiceRef !== null || $invoiceReceipt !== null) && ! $creditNoteDone)
            || ($invoiceRef === null && $invoiceReceipt === null && $obligationRef !== null && ! $adjustObligDone);

        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
        if (! is_array($replay['compensation_intent'] ?? null)) {
            $replay['compensation_intent'] = [
                'started_at' => $now,
                'reason' => 'reconciler_compensation',
                'invoice_ref' => $invoiceRef,
                'command_keys' => [
                    'reverse_allocation' => $reverseAllocKey,
                    'credit_note' => $creditNoteKey,
                    'adjust_obligation' => $adjustObligKey,
                ],
            ];
            if ($needsRemoteWork) {
                // B3 & M1: Persist compensation intent via strict CAS BEFORE issuing any remote compensation command.
                $expectedIntentVersion = $version + 1;
                $intentCas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
                    'state' => 'unknown',
                    'invoice_ref' => $invoiceRef,
                    'min_required_seq' => $minSeq,
                    'replay_payload' => $replay,
                ]);
                $intentRowReplay = BilliumRustPaymentFacade::decodeReplayPayload($intentCas['row']['replay_payload'] ?? []);
                if (! $intentCas['applied']
                    || (string) ($intentCas['row']['state'] ?? '') !== 'unknown'
                    || (int) ($intentCas['row']['version'] ?? 0) !== $expectedIntentVersion
                    || ! is_array($intentRowReplay['compensation_intent'] ?? null)
                ) {
                    $outcome = $this->outcomeFromRow($acquisitionId, $intentCas['row'], $minSeq, $invoiceRef, null);
                    if ($this->hasUnresolvedDispatchOwnership((string) ($intentCas['row']['state'] ?? ''), $intentCas['row'], $intentRowReplay)) {
                        $outcome['compensation_deferred'] = true;
                        $outcome['deferral_reason'] = 'unresolved_dispatch_claim';
                    }

                    return $outcome;
                }
                $version = $expectedIntentVersion;
                $minSeq = max($minSeq, (int) ($intentCas['row']['min_required_seq'] ?? 0));
            }
        } elseif ($this->updateSaga === null) {
            // B3: Even on retry with pre-existing compensation_intent in memory, verify current DB row
            // was not claimed for dispatch or resolved terminally before issuing remote compensation commands.
            $liveRow = $this->loadCurrentRow($acquisitionId, $sellerRef);
            if ($liveRow !== null) {
                $liveState = (string) ($liveRow['state'] ?? '');
                $liveReplay = BilliumRustPaymentFacade::decodeReplayPayload($liveRow['replay_payload'] ?? []);
                if (in_array($liveState, BilliumRustPaymentFacade::TERMINAL_STATES, true)) {
                    return $this->outcomeFromRow($acquisitionId, $liveRow, $minSeq, $invoiceRef, null);
                }
                if ($this->hasUnresolvedDispatchOwnership($liveState, $liveRow, $liveReplay)) {
                    return $this->outcomeFromRow($acquisitionId, $liveRow, $minSeq, $invoiceRef, null) + [
                        'compensation_deferred' => true,
                        'deferral_reason' => 'unresolved_dispatch_claim',
                    ];
                }
            }
        }

        $actions = [];
        try {
            if ($allocationRef !== null) {
                if (! $reverseAllocDone) {
                    $resp = $this->receivables->reverseAllocation(
                        $sellerRef,
                        $authorityEpoch,
                        $reverseAllocKey,
                        $acquisitionId,
                        BilliumRustPaymentFacade::buildReverseAllocationInput($replay, $allocationRef, $legacyDigest),
                    );
                    $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                    $actions[] = 'reverseAllocation';
                } else {
                    $actions[] = 'reverseAllocation:recovered';
                }
            }

            if ($invoiceRef !== null || $invoiceReceipt !== null) {
                if (! $creditNoteDone) {
                    $targetInvoiceRef = $invoiceRef ?? (string) ($replay['invoice_ref'] ?? '');
                    $resp = $this->receivables->issueCreditNote(
                        $sellerRef,
                        $authorityEpoch,
                        $creditNoteKey,
                        $acquisitionId,
                        BilliumRustPaymentFacade::buildIssueCreditNoteInput($replay, $targetInvoiceRef),
                    );
                    $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                    $actions[] = 'issueCreditNote';
                } else {
                    $actions[] = 'issueCreditNote:recovered';
                }
            } elseif ($obligationRef !== null) {
                if (! $adjustObligDone) {
                    $resp = $this->receivables->adjustObligation(
                        $sellerRef,
                        $authorityEpoch,
                        $adjustObligKey,
                        $acquisitionId,
                        BilliumRustPaymentFacade::buildAdjustObligationInput($replay, $obligationRef),
                    );
                    $minSeq = max($minSeq, BilliumRustPaymentFacade::extractJournalSeq($resp));
                    $actions[] = 'adjustObligation';
                } else {
                    $actions[] = 'adjustObligation:recovered';
                }
            } elseif ($creditNoteDone) {
                $actions[] = 'issueCreditNote:recovered';
            } elseif ($adjustObligDone) {
                $actions[] = 'adjustObligation:recovered';
            }
        } catch (ProblemException $e) {
            if (BilliumRustPaymentFacade::isDeterministicRejection($e)) {
                $replay['compensation_evidence'] = [
                    'status' => 'rejected_requires_compensation',
                    'invoice_ref' => $invoiceRef,
                    'rejection_code' => $e->problemCode,
                    'http_status' => $e->status,
                    'requires_compensation' => true,
                    'recorded_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP'),
                ];

                return $this->markRejected($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, null, $e->problemCode, $replay);
            }

            return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, null, $replay);
        } catch (ConnectionException|RequestException|UnexpectedValueException|DomainException) {
            return $this->stayUnknown($acquisitionId, $sellerRef, $version, $minSeq, $invoiceRef, null, $replay);
        }

        $replay['compensation_intent']['completed_at'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
        $replay['compensation_evidence'] = [
            'status' => 'compensated',
            'actions' => $actions,
            'invoice_ref' => $invoiceRef,
            'journal_seq' => $minSeq,
            'recorded_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP'),
        ];

        $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
            'state' => 'compensated',
            'invoice_ref' => $invoiceRef,
            'min_required_seq' => $minSeq,
            'replay_payload' => $replay,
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
     * Only the durable writer-admitted attempt can authorize recovery. Compensation additionally
     * requires signed retirement and egress closure, then a single versioned transfer of ownership.
     *
     * @param  array<string, mixed>  $saga
     * @param  array<string, mixed>  $stepInputs
     * @return array<string, mixed>
     */
    public function resolveAmbiguousDispatchOwnership(
        array $saga,
        ProviderLookupResult $providerResolution,
        bool $compensateAfterRelease = false,
        array $stepInputs = [],
    ): array {
        $acquisitionId = (string) $saga['acquisition_id'];
        $sellerRef = (string) $saga['seller_ref'];
        $current = $this->loadCurrentRow($acquisitionId, $sellerRef);
        if ($current === null || (int) $current['version'] !== (int) ($saga['version'] ?? 0)) {
            return ['acquisition_id' => $acquisitionId, 'outcome' => $current['state'] ?? 'unknown',
                'dispatch_claim_released' => false, 'compensation_deferred' => true, 'deferral_reason' => 'stale_dispatch_claim'];
        }
        $saga = $current;
        $paymentRef = (string) ($saga['payment_ref'] ?? '');
        $version = (int) ($saga['version'] ?? 1);
        $minSeq = (int) ($saga['min_required_seq'] ?? 0);
        $invoiceRef = is_string($saga['invoice_ref'] ?? null) && $saga['invoice_ref'] !== '' ? $saga['invoice_ref'] : null;
        $executionId = is_string($saga['execution_id'] ?? null) && $saga['execution_id'] !== '' ? $saga['execution_id'] : null;
        $state = (string) ($saga['state'] ?? 'unknown');
        $replay = BilliumRustPaymentFacade::decodeReplayPayload($saga['replay_payload'] ?? []);

        if (in_array($state, BilliumRustPaymentFacade::TERMINAL_STATES, true)) {
            return $this->outcomeFromRow($acquisitionId, $saga, $minSeq, $invoiceRef, $executionId);
        }

        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
        $deferred = [
            'acquisition_id' => $acquisitionId, 'outcome' => $state, 'invoice_ref' => $invoiceRef,
            'execution_id' => $executionId, 'min_required_seq' => $minSeq, 'dispatch_claim_released' => false,
            'compensation_deferred' => true, 'deferral_reason' => 'ambiguous_provider_execution',
        ];
        $dispatchClaim = $replay['dispatch_claim'] ?? [];
        $attempt = $dispatchClaim['attempt'] ?? null;
        $absence = $providerResolution->absence;
        $snapshot = $providerResolution->snapshot;
        if ($state !== 'dispatched' || $executionId === null || $paymentRef === ''
            || ($dispatchClaim['status'] ?? null) !== 'active'
            || ($dispatchClaim['execution_id'] ?? null) !== $executionId
            || ($replay['execution_id'] ?? null) !== $executionId || ($replay['payment_ref'] ?? null) !== $paymentRef
            || ($replay['provider'] ?? null) !== 'yookassa' || ! empty($saga['shadow_only']) || ! empty($replay['shadow_only'])
            || ! in_array($saga['acquisition_kind'], [BilliumRustPaymentFacade::KIND_ACQUIRING, BilliumRustPaymentFacade::KIND_REFUND], true)
            || (int) $saga['authority_epoch'] !== $this->config->authorityEpochFor($sellerRef)
            || isset($replay['compensation_intent']) || isset($replay['compensation_evidence'])
            || $this->credentials === null || ($snapshot === null && $absence === null)
            || $this->connection()->transactionLevel() !== 0
        ) {
            return $deferred;
        }

        $kind = $saga['acquisition_kind'] === BilliumRustPaymentFacade::KIND_REFUND ? EffectKind::Refund : EffectKind::Charge;
        $providerStatus = null;
        $providerRef = null;
        try {
            EdufyDispatchEgress::assertTx0();
            $binding = $this->dispatchBinding($replay, $providerResolution);
            if ($binding->scope->sellerRef !== $sellerRef || $binding->scope->installationRef !== $this->config->installationRef
                || $binding->scope->environment !== (in_array($this->config->environment, ['live', 'production'], true) ? 'live' : 'test')
                || $binding->rootOperationRef !== ($kind === EffectKind::Refund ? ($replay['original_payment_ref'] ?? null) : $paymentRef)
                || $binding->driverId !== 'yookassa' || $binding->driverContractVersion !== 'yookassa.v1'
                || ($attempt !== null && (($attempt['operation_ref'] ?? null) !== $paymentRef
                    || ($attempt['attempt_ref'] ?? null) !== ($dispatchClaim['task_id'] ?? null)))
            ) {
                throw new DomainException('Dispatch binding mismatch.');
            }

            if ($snapshot !== null) {
                $verified = $this->verifiedProviderResult($providerResolution, $binding, $kind, $replay, $saga['external_payment_ref'] ?? null);
                $providerStatus = $verified['provider_status'];
                $providerRef = $verified['external_payment_ref'];
                $replay['verified_dispatch'] = $verified;
            } elseif (isset($replay['verified_dispatch']) || ! empty($saga['external_payment_ref'])) {
                return $deferred;
            }
            if ($absence !== null || $providerStatus === 'canceled') {
                $this->verifyRetirement($dispatchClaim, $binding, $kind, $replay, $absence);
            }
        } catch (\Exception|\TypeError|\ValueError) {
            if ($snapshot !== null) {
                PullHostSpiWorker::recordProviderDiscrepancy($this->connection(), $sellerRef, $paymentRef, $replay, 'dispatch_recovery_mismatch');
            }

            return $deferred;
        }

        if ($absence !== null || $providerStatus === 'canceled') {
            $dispatchClaim['status'] = 'released_verified_absent';
            $dispatchClaim['resolved_at'] = $now;
            $dispatchClaim['resolution_state'] = $providerResolution->state->value;
            $dispatchClaim['resolution_provider_status'] = $providerStatus;
            $replay['dispatch_claim'] = $dispatchClaim;
            $replay['dispatch_resolution'] = [
                'state' => $providerResolution->state->value,
                'provider_status' => $providerStatus,
                'provider_ref' => $providerRef,
                'absence_certificate_ref' => $absence?->certificateRef,
                'reason' => $providerResolution->reasonCode,
                'resolved_at' => $now,
            ];
            $replay['compensation_intent'] = [
                'started_at' => $now,
                'reason' => 'ambiguous_dispatch_resolved_for_compensation',
                'invoice_ref' => $invoiceRef,
                'command_keys' => [
                    'reverse_allocation' => BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_COMPENSATE_REVERSE_ALLOCATION),
                    'credit_note' => BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_COMPENSATE_CREDIT_NOTE),
                    'adjust_obligation' => BilliumRustPaymentFacade::commandKey($acquisitionId, BilliumRustPaymentFacade::STEP_COMPENSATE_ADJUST_OBLIGATION),
                ],
            ];

            $fields = [
                'state' => 'unknown',
                'invoice_ref' => $invoiceRef,
                'min_required_seq' => $minSeq,
                'replay_payload' => $replay,
            ];
            if ($providerRef !== null) {
                $fields['external_payment_ref'] = $providerRef;
            }

            $expectedVersion = $version + 1;
            $cas = $this->persistCasUpdate(
                $acquisitionId,
                $sellerRef,
                $version,
                $fields,
                allowedFromOverride: ['dispatched'],
            );
            $reloadedReplay = BilliumRustPaymentFacade::decodeReplayPayload($cas['row']['replay_payload'] ?? []);
            if (! $cas['applied']
                || (string) ($cas['row']['state'] ?? '') !== 'unknown'
                || (int) ($cas['row']['version'] ?? 0) !== $expectedVersion
                || ! is_array($reloadedReplay['compensation_intent'] ?? null)
            ) {
                return $this->outcomeFromRow($acquisitionId, $cas['row'], $minSeq, $invoiceRef, $executionId) + [
                    'dispatch_claim_released' => false,
                ];
            }

            if ($compensateAfterRelease) {
                return $this->reconcileOne($cas['row'], compensate: true, stepInputs: $stepInputs) + [
                    'dispatch_claim_released' => true,
                ];
            }

            return $this->outcomeFromRow($acquisitionId, $cas['row'], $minSeq, $invoiceRef, $executionId) + [
                'dispatch_claim_released' => true,
            ];
        }

        $succeeded = $providerStatus === 'succeeded';
        $dispatchClaim['status'] = $succeeded ? 'resolved' : 'active';
        $dispatchClaim['resolved_provider_status'] = $providerStatus;
        $dispatchClaim['resolved_at'] = $now;
        $replay['dispatch_claim'] = $dispatchClaim;
        $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $version, [
            'state' => $succeeded ? 'succeeded' : 'dispatched',
            'min_required_seq' => $minSeq,
            'replay_payload' => $replay,
            'external_payment_ref' => $providerRef,
        ], allowedFromOverride: ['dispatched']);

        return $this->outcomeFromRow($acquisitionId, $cas['row'], $minSeq, $invoiceRef, $executionId) + [
            'dispatch_claim_released' => false,
            'compensation_deferred' => true,
            'deferral_reason' => 'provider_execution_exists',
        ];
    }

    /** @param array<string, mixed> $replay */
    private function dispatchBinding(array $replay, ProviderLookupResult $resolution): FrozenBinding
    {
        $attempt = $replay['dispatch_claim']['attempt'] ?? null;
        if (is_array($attempt)) {
            return ExecutionCodec::decode(FrozenBinding::class, ExecutionCodec::encode($attempt['binding'] ?? null));
        }

        // Older pending rows already carry the writer binding. Its scope must also match the
        // authenticated evidence and binding digest below. Never reconstruct it from current credentials.
        $frozen = $replay['verified_dispatch']['frozen_binding'] ?? null;
        if (! is_array($frozen) || $resolution->evidence === null || ($replay['verified_dispatch']['provider_status'] ?? null) !== 'pending') {
            throw new DomainException('Missing writer-admitted binding.');
        }

        return new FrozenBinding(
            $resolution->evidence->scope, $frozen['execution_profile'], $frozen['business_intent_ref'],
            $frozen['root_operation_ref'], $frozen['merchant_revision_ref'], $frozen['merchant_account_ref'],
            $frozen['driver_id'], $frozen['driver_contract_version'], $frozen['capability_digest'],
            $frozen['semantic_digest'], $frozen['canonicalization_version'], $frozen['collection_authorization_ref'] ?? null,
            $frozen['source_context'],
        );
    }

    /**
     * @param  array<string, mixed>  $replay
     * @return array<string, mixed>
     */
    private function verifiedProviderResult(
        ProviderLookupResult $result,
        FrozenBinding $binding,
        EffectKind $kind,
        array $replay,
        ?string $externalRef,
    ): array {
        $snapshot = $result->snapshot;
        $evidence = $result->evidence;
        $previous = $replay['verified_dispatch'] ?? [];
        $merchant = PullHostSpiWorker::merchantBindingFields($binding);
        $frozen = PullHostSpiWorker::frozenBindingFields($binding);
        if ($snapshot === null || $evidence === null || $evidence->signatureVerdict !== 'authenticated'
            || $evidence->scope != $binding->scope || $snapshot->merchantAccountRef !== $binding->merchantAccountRef
            || $snapshot->materialDigest !== $evidence->payloadDigest || $snapshot->evidenceRefs !== [$evidence->evidenceRef]
            || $snapshot->kind !== $kind || $snapshot->operationRef !== $replay['payment_ref']
            || $snapshot->providerReference !== $replay['execution_id'] || $snapshot->bindingDigest !== AuthorityClaims::bindingDigest($binding)
            || $snapshot->providerOperationId === null || ($externalRef !== null && $externalRef !== $snapshot->providerOperationId)
            || ($previous['external_payment_ref'] ?? $snapshot->providerOperationId) !== $snapshot->providerOperationId
            || ($previous['execution_id'] ?? $replay['execution_id']) !== $replay['execution_id']
            || ExecutionCodec::differs($previous['merchant_binding'] ?? $merchant, $merchant)
            || ExecutionCodec::differs($previous['frozen_binding'] ?? $frozen, $frozen)
        ) {
            throw new DomainException('Provider recovery identity mismatch.');
        }

        $material = $this->credentials->verified($evidence, 'yookassa', $binding->merchantAccountRef);
        $status = match ($material['status'] ?? null) {
            'succeeded' => 'succeeded',
            'pending', 'waiting_for_capture' => 'pending',
            'canceled' => 'declined',
            default => throw new DomainException('Unknown provider status.'),
        };
        if (($material['operation'] ?? null) !== $snapshot->operationRef || ($material['kind'] ?? null) !== $kind->value
            || ($material['id'] ?? null) !== $snapshot->providerOperationId || ($material['reference'] ?? null) !== $snapshot->providerReference
            || ($material['binding'] ?? null) !== $snapshot->bindingDigest || $status !== $snapshot->normalizedStatus
            || ($result->state === ProviderLookupState::Pending) !== ($status === 'pending')
        ) {
            throw new DomainException('Inconsistent provider material.');
        }

        // YooKassa supplies cumulative totals as well as the amount of this operation.
        $amount = Money::parse($material['amount']['value'] ?? '', $material['amount']['currency'] ?? '');
        $refund = $kind === EffectKind::Refund;
        $total = $refund ? $snapshot->refundedTotal : $snapshot->capturedTotal;
        $payment = Money::parse($material['paymentAmount']['value'] ?? '', $material['paymentAmount']['currency'] ?? '');
        $signedTotal = $refund
            ? Money::parse($material['refunded']['value'] ?? '', $material['refunded']['currency'] ?? '')
            : $payment;
        $settled = $status === 'succeeded';
        if ($amount->minor <= 0 || $amount->minor !== ($replay['amount_minor'] ?? null)
            || $amount->currency->code !== ($replay['currency'] ?? null) || $snapshot->currency !== $amount->currency->code
            || $total->currency->code !== $snapshot->currency || $payment->currency->code !== $snapshot->currency
            || (! $refund && ($payment != $amount || ($material['paymentStatus'] ?? null) !== $material['status']))
            || ($refund && (($material['paymentStatus'] ?? null) !== 'succeeded' || $snapshot->capturedTotal != $payment
                || $payment->minor < $amount->minor || $total->minor > $payment->minor || $total->minor < 0))
            || (($refund || $settled) && $signedTotal != $total)
            || ($settled && ($snapshot->operationAmount != $amount || $total->minor < $amount->minor))
            || (! $settled && (($snapshot->operationAmount?->minor ?? 0) !== 0 || (! $refund && $total->minor !== 0)))
        ) {
            throw new DomainException('Provider recovery monetary mismatch.');
        }

        return array_replace($previous, [
            'external_payment_ref' => $snapshot->providerOperationId,
            'execution_id' => $snapshot->providerReference,
            'provider_status' => $status === 'declined' ? 'canceled' : $status,
            // A refund total can include earlier refunds. Only credit this operation's signed amount.
            'verified_amount_minor' => $amount->minor,
            'verified_currency' => $amount->currency->code,
            'provider_evidence_digest' => $evidence->payloadDigest,
        ]) + ['merchant_binding' => $merchant, 'frozen_binding' => $frozen];
    }

    /**
     * @param  array<string, mixed>  $claim
     * @param  array<string, mixed>  $replay
     */
    private function verifyRetirement(array $claim, FrozenBinding $binding, EffectKind $kind, array $replay, ?AbsenceCertificate $absence): void
    {
        $data = $claim['attempt'] ?? null;
        if (! is_array($data) || empty($data['request_deadline']) || empty($claim['claimed_at'])
            || empty($data['egress_fence_ref']) || empty($data['attempt_ref']) || empty($data['ticket_ref'])
            || empty($data['lease_fence']) || empty($data['capabilities'])) {
            throw new DomainException('No durable dispatch fence.');
        }
        $cap = ExecutionCodec::decode(CapabilitySnapshot::class, ExecutionCodec::encode($data['capabilities']));
        $started = new DateTimeImmutable($claim['claimed_at']);
        $deadline = new DateTimeImmutable($data['request_deadline']);
        if ($deadline <= $started || $deadline > new DateTimeImmutable || $cap->digest !== $binding->capabilityDigest
            || $cap->merchantAccountRef !== $binding->merchantAccountRef || $cap->driverId !== $binding->driverId
            || $cap->driverContractVersion !== $binding->driverContractVersion || ! in_array($kind, $cap->supportedEffects, true)
            || $cap->qualificationMode !== QualificationMode::ProviderVerified) {
            throw new DomainException('Active or unqualified dispatch attempt.');
        }

        $operationRef = $data['operation_ref'];
        $closed = $this->credentials->claims('closed-dispatch', [$binding, $operationRef, $claim['execution_id'],
            $cap->details->lookupNamespace, $cap->qualificationEvidenceRef]);
        if (($closed['retired'] ?? null) !== true || ($closed['egressClosed'] ?? null) !== true
            || ($closed['egressFenceRef'] ?? null) !== $data['egress_fence_ref'] || ($closed['effectKind'] ?? null) !== $kind->value
            || ($closed['attemptRef'] ?? $data['attempt_ref']) !== $data['attempt_ref']
            || ($closed['ticketRef'] ?? $data['ticket_ref']) !== $data['ticket_ref']
            || empty($closed['coverageFrom']) || empty($closed['coverageThrough'])
            || new DateTimeImmutable($closed['coverageFrom']) > $started
            || new DateTimeImmutable($closed['coverageThrough']) < $deadline
            || new DateTimeImmutable($closed['coverageThrough']) > new DateTimeImmutable) {
            throw new DomainException('Dispatcher retirement or egress closure unproven.');
        }
        if ($absence === null) {
            return;
        }
        if ($this->absenceVerifier === null || ! $cap->inventoryComplete
            || $absence->egressFenceRef !== $data['egress_fence_ref'] || $absence->certificateRef !== ($closed['certificateRef'] ?? null)
            || $absence->retirementProofDigest !== ($closed['retirementProofDigest'] ?? null)
            || $absence->closedDispatchManifestDigest !== ($closed['closedDispatchManifestDigest'] ?? null)
            || $absence->coverageFrom != new DateTimeImmutable($closed['coverageFrom'])
            || $absence->coverageThrough != new DateTimeImmutable($closed['coverageThrough'])) {
            throw new DomainException('Absence does not match the retired attempt.');
        }

        $operation = new OperationRecord(1, $operationRef, $binding->rootOperationRef, $kind, $binding,
            new Money($replay['amount_minor'], Currency::of($replay['currency'])), $data['lease_fence'],
            'dispatched', $binding->semanticDigest, null, $started);
        $attempt = new AttemptRecord(1, $data['attempt_ref'], $operationRef, $claim['execution_id'], AttemptState::Unknown,
            $data['lease_fence'], null, null, null, null, $data['ticket_ref'], $binding->semanticDigest, $started, $deadline, null);
        VerifiedAbsence::verify($this->absenceVerifier, $absence, $operation, $attempt, $cap);
    }

    /**
     * B3: Return true when a worker dispatch claim or unresolved provider execution currently owns the
     * acquisition and therefore prohibits competing compensation until explicitly resolved.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $replay
     */
    private function hasUnresolvedDispatchOwnership(string $state, array $row, array $replay): bool
    {
        if ($state === 'dispatched') {
            return true;
        }

        $claim = $replay['dispatch_claim'] ?? null;
        if (is_array($claim)) {
            $claimStatus = (string) ($claim['status'] ?? 'active');
            if ($claimStatus !== 'released_verified_absent') {
                return true;
            }
        }

        $verified = $replay['verified_dispatch'] ?? null;
        $providerStatus = is_array($verified) ? strtolower(trim((string) ($verified['provider_status'] ?? ''))) : '';
        $providerTerminalFailure = in_array($providerStatus, ['canceled', 'cancelled', 'failed', 'failed-terminal'], true);
        if (is_array($verified) && ! $providerTerminalFailure) {
            return true;
        }

        $extRef = $row['external_payment_ref'] ?? null;
        if (is_string($extRef) && trim($extRef) !== '' && ! $providerTerminalFailure) {
            return true;
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function loadCurrentRow(string $acquisitionId, string $sellerRef): ?array
    {
        try {
            $db = $this->connection();
            $row = $db->table($this->acquisitionsTable($db))
                ->where('acquisition_id', $acquisitionId)
                ->where('seller_ref', $sellerRef)
                ->first();

            return $row !== null ? (array) $row : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * B3: Detect any remote compensation operation already committed in Rust causation receipts.
     *
     * @param  list<array<string, mixed>>  $causationReceipts
     * @return array{any: bool, credit_note: bool, reverse_allocation: bool, adjust_obligation: bool}
     */
    private function detectCompensationInCausation(array $causationReceipts): array
    {
        $result = [
            'any' => false,
            'credit_note' => false,
            'reverse_allocation' => false,
            'adjust_obligation' => false,
        ];

        foreach ($causationReceipts as $receipt) {
            if (! is_array($receipt)) {
                continue;
            }
            $op = self::stringField($receipt, ['operation', 'command_class', 'commandClass', 'event_type', 'eventType']);
            $hasCreditNoteRef = self::stringField($receipt, ['creditNoteRef', 'credit_note_ref']) !== null;
            if ($hasCreditNoteRef || in_array($op, ['issueCreditNote', 'credit_note.issued'], true)) {
                $result['credit_note'] = true;
                $result['any'] = true;
            }
            if (in_array($op, ['reverseAllocation', 'allocation.reversed'], true)) {
                $result['reverse_allocation'] = true;
                $result['any'] = true;
            }
            if (in_array($op, ['adjustObligation', 'obligation.adjusted'], true)) {
                $result['adjust_obligation'] = true;
                $result['any'] = true;
            }
        }

        return $result;
    }

    /**
     * M1: Determine whether an intermediate CAS update lost to a competing writer or was superseded
     * between UPDATE and reload by a terminal or compensation transition.
     *
     * @param  array{applied: bool, row: array<string, mixed>}  $cas
     */
    private function shouldAbortForwardAfterCas(array $cas, string $expectedState, int $expectedNextVersion): bool
    {
        if (! $cas['applied']) {
            return true;
        }
        $rowState = (string) ($cas['row']['state'] ?? '');
        $rowVersion = (int) ($cas['row']['version'] ?? 0);
        if ($rowState !== $expectedState || $rowVersion !== $expectedNextVersion) {
            return true;
        }
        if (in_array($rowState, BilliumRustPaymentFacade::TERMINAL_STATES, true)) {
            return true;
        }
        $rowReplay = BilliumRustPaymentFacade::decodeReplayPayload($cas['row']['replay_payload'] ?? []);

        return is_array($rowReplay['compensation_intent'] ?? null)
            || is_array($rowReplay['compensation_evidence'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function outcomeFromRow(
        string $acquisitionId,
        array $row,
        int $minSeq,
        ?string $invoiceRef,
        ?string $executionId,
    ): array {
        return [
            'acquisition_id' => $acquisitionId,
            'outcome' => (string) ($row['state'] ?? 'unknown'),
            'invoice_ref' => is_string($row['invoice_ref'] ?? null) && $row['invoice_ref'] !== '' ? $row['invoice_ref'] : $invoiceRef,
            'execution_id' => is_string($row['execution_id'] ?? null) && $row['execution_id'] !== '' ? $row['execution_id'] : $executionId,
            'min_required_seq' => max($minSeq, (int) ($row['min_required_seq'] ?? 0)),
        ];
    }

    /**
     * @param  array<string, mixed>  $replay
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
     * @param  array<string, mixed>  $replay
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
     * @param  array<string, mixed>  $replay
     * @return array<string, mixed>
     */
    private function buildAdmitInputFromReplay(array $replay, ?string $invoiceRef): array
    {
        if ($replay === []) {
            throw new DomainException('Immutable replay_payload is required to replay admitPaymentExecution.');
        }

        return BilliumRustPaymentFacade::buildAdmitPaymentExecutionInput($replay, $invoiceRef);
    }

    /**
     * @param  array<string, mixed>|null  $replay
     * @return array<string, mixed>
     */
    private function stayUnknown(
        string $acquisitionId,
        string $sellerRef,
        int $expectedVersion,
        int $minSeq,
        ?string $invoiceRef,
        ?string $executionId,
        ?array $replay = null,
    ): array {
        $update = ['state' => 'unknown', 'min_required_seq' => $minSeq];
        if ($invoiceRef !== null) {
            $update['invoice_ref'] = $invoiceRef;
        }
        if ($executionId !== null) {
            $update['execution_id'] = $executionId;
        }
        if ($replay !== null) {
            $update['replay_payload'] = $replay;
        }
        $cas = $this->persistCasUpdate($acquisitionId, $sellerRef, $expectedVersion, $update);
        $updated = $cas['row'];

        return [
            'acquisition_id' => $acquisitionId,
            'outcome' => (string) ($updated['state'] ?? 'unknown'),
            'min_required_seq' => max($minSeq, (int) ($updated['min_required_seq'] ?? 0)),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $replay
     * @return array<string, mixed>
     */
    private function markRejected(
        string $acquisitionId,
        string $sellerRef,
        int $expectedVersion,
        int $minSeq,
        ?string $invoiceRef,
        ?string $executionId,
        string $problemCode,
        ?array $replay = null,
    ): array {
        $update = ['state' => 'failed', 'min_required_seq' => $minSeq];
        if ($invoiceRef !== null) {
            $update['invoice_ref'] = $invoiceRef;
        }
        if ($executionId !== null) {
            $update['execution_id'] = $executionId;
        }
        if ($replay !== null) {
            $update['replay_payload'] = $replay;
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

        $base = static function () use ($db, $table, $sellerRef) {
            $q = $db->table($table);
            if ($sellerRef !== null && $sellerRef !== '') {
                $q->where('seller_ref', $sellerRef);
            }

            return $q;
        };

        // B4: Never select invoiced `b2b_invoice` rows as stuck! Only `unknown` rows,
        // stale non-terminal `acquiring` rows, or stale `requested` b2b_invoice/refund rows.
        $merged = [];
        foreach ([
            $base()->where('state', 'unknown')->orderBy('updated_at')->limit($limit)->get(),
            $base()->where('acquisition_kind', BilliumRustPaymentFacade::KIND_ACQUIRING)
                ->whereIn('state', ['requested', 'invoiced', 'intent_declared'])
                ->where('updated_at', '<=', $cutoff)->orderBy('updated_at')->limit($limit)->get(),
            $base()->whereIn('acquisition_kind', [
                BilliumRustPaymentFacade::KIND_B2B_INVOICE,
                BilliumRustPaymentFacade::KIND_REFUND,
            ])->where('state', 'requested')->where('updated_at', '<=', $cutoff)->orderBy('updated_at')->limit($limit)->get(),
        ] as $rows) {
            foreach ($rows as $row) {
                $arr = (array) $row;
                $merged[(string) ($arr['id'] ?? spl_object_id($row))] = $arr;
            }
        }
        usort($merged, static fn (array $a, array $b): int => strcmp((string) ($a['updated_at'] ?? ''), (string) ($b['updated_at'] ?? '')));

        return array_slice($merged, 0, $limit);
    }

    /**
     * Seller-scoped CAS update with monotonic `min_required_seq` (M1, M2).
     *
     * @param  array<string, mixed>  $fields
     * @param  ?list<string>  $allowedFromOverride
     * @return array{applied: bool, row: array<string, mixed>}
     */
    private function persistCasUpdate(
        string $acquisitionId,
        string $sellerRef,
        int $expectedVersion,
        array $fields,
        ?array $allowedFromOverride = null,
    ): array {
        $targetState = (string) ($fields['state'] ?? '');
        $allowedFrom = $allowedFromOverride
            ?? (BilliumRustPaymentFacade::ALLOWED_TRANSITIONS[$targetState]
                ?? throw new LogicException("Unsupported saga target state '{$targetState}'."));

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

        return [
            'applied' => false,
            'row' => $fields + ['acquisition_id' => $acquisitionId, 'seller_ref' => $sellerRef, 'version' => $expectedVersion],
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
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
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
