<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billing\Infrastructure\Documents\DeterministicPdf;
use Billium\Laravel\DocumentsClient;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ProblemException;
use chillerlan\QRCode\QRCode;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Edufy\Wire\Client\CallContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use LogicException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Tariffler\Core\Data\Ref as TarifflerRef;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Tenant\Enums\ContextKind;
use Throwable;

/**
 * Dedicated out-of-FPM pull-mode Host SPI worker for Billium-Rust (S03/S04/S05).
 *
 * Leases `dispatch_payment`, `render_document`, and `fiscalize` tasks via `ExecutionTaskClient`,
 * enforces authenticated tenant frames and Tx0 egress, verifies local admission & Tariffler
 * refund freezes before PSP calls, renders PDFs via DeterministicPdf + Files Vault, executes
 * ATOL v5 fiscalization via AtolFiscalClient, and renews leases around external I/O.
 */
final readonly class PullHostSpiWorker
{
    /** @var list<string> */
    public const array DEFAULT_KINDS = ['dispatch_payment', 'render_document', 'fiscalize'];

    public const string RENDERER_LABEL = 'edufy.primary-documents@1';

    private const int FILES_INLINE_LIMIT_BYTES = 15_728_640;

    private const int FILES_MAX_BYTES = 524_288_000;

    private const string DOCUMENT_TIME_OFFSET = '+03:00';

    private const float MIN_OPERATION_LEASE_SECONDS = 20.0;

    private const float LEASE_CLOCK_SKEW_SECONDS = 1.0;

    /** @var list<string> */
    private const array STALE_EPOCH_CODES = ['stale_authority_epoch', 'parked_stale_epoch'];

    /** @var list<string> */
    private const array LEASE_LOST_CODES = ['lease_expired', 'lease_lost', 'invalid_lease', 'lease_conflict', 'command_conflict'];

    /**
     * @param  ?Closure(array<string, mixed>, string, array<string, string>): array<string, mixed>  $paymentDispatcher
     * @param  ?Closure(array<string, mixed>): array<string, mixed>  $documentRenderer
     * @param  ?Closure(array<string, mixed>): array<string, mixed>  $fiscalizer
     * @param  ?Closure(string, string, string, array<string, mixed>): array{shopId: string, secretKey: string, merchantAccountRef?: string, returnUrl?: string, method?: string}  $merchantAuthResolver
     * @param  ?Closure(string, array<string, mixed>, string): void  $dispatchAuthorizer
     * @param  ?Closure(string, array<string, mixed>): void  $refundFreezeVerifier
     * @param  ?Closure(string, string): ?string  $originalPaymentLookup
     * @param  ?Closure(string, string, array<string, mixed>, int): void  $dispatchResultPersister
     * @param  ?Closure(string, array<string, mixed>): array{document: array<string, mixed>, auth: array<string, mixed>, external_id: string, receipt_kind: string, amount_minor: int, currency: string, provider_receipt_id: ?string, basis?: array<string, mixed>}  $fiscalContextResolver
     * @param  ?Closure(): float  $clock
     */
    public function __construct(
        private ExecutionTaskClient $execution,
        private EdufyBilliumRustConfig $config,
        private ?ProviderHttpEgress $egress = null,
        private ?HttpDocumentVaultClient $vault = null,
        private ?AtolFiscalClient $atol = null,
        private ?HostAuthorityCredentials $credentials = null,
        private ?Closure $paymentDispatcher = null,
        private ?Closure $documentRenderer = null,
        private ?Closure $fiscalizer = null,
        private ?Closure $merchantAuthResolver = null,
        private ?Closure $dispatchAuthorizer = null,
        private ?Closure $refundFreezeVerifier = null,
        private ?Closure $originalPaymentLookup = null,
        private ?Closure $dispatchResultPersister = null,
        private ?Closure $fiscalContextResolver = null,
        private ?ConnectionInterface $db = null,
        private ?Closure $clock = null,
        private ?TenantRuntime $tenant = null,
        private ?DocumentsClient $documents = null,
    ) {}

    /**
     * @param  ?list<string>  $kinds
     * @return array{seller_ref: string, leased: int, completed: int, blocked_outgoing: int, parked_stale_epoch: int, lease_lost: int, failed: int, tasks: list<array<string, mixed>>}
     */
    public function pollOnce(
        string $sellerRef,
        ?array $kinds = null,
        ?int $maxTasks = null,
        ?int $leaseTtlSeconds = null,
        ?int $authorityEpoch = null,
    ): array {
        self::assertConsoleOnly();
        TransactionGuard::assertTx0();

        return $this->runInSellerFrame(
            $sellerRef,
            fn (): array => $this->pollOnceScoped($sellerRef, $kinds, $maxTasks, $leaseTtlSeconds, $authorityEpoch),
        );
    }

    /** @return array<string, mixed> */
    public function heartbeat(string $sellerRef, string $taskId, string $leaseToken, ?int $authorityEpoch = null): array
    {
        self::assertConsoleOnly();
        $epoch = $authorityEpoch ?? $this->config->authorityEpochFor($sellerRef);

        return $this->execution->heartbeatHostTask($sellerRef, $taskId, $leaseToken, $epoch);
    }

    /** @return array{seller_ref: string, checked: int, promoted: int, still_rendered: int, errors: int} */
    public function reconcileRenderedDocuments(string $sellerRef, ?int $authorityEpoch = null, int $limit = 50): array
    {
        self::assertConsoleOnly();
        TransactionGuard::assertTx0();

        return $this->runInSellerFrame($sellerRef, function () use ($sellerRef, $authorityEpoch, $limit): array {
            $summary = ['seller_ref' => $sellerRef, 'checked' => 0, 'promoted' => 0, 'still_rendered' => 0, 'errors' => 0];
            $db = $this->dbOrNull();
            if ($db === null || $this->documents === null) {
                return $summary;
            }
            $table = self::tableName($db, 'bil_document_projections');
            $epoch = $authorityEpoch ?? $this->config->authorityEpochFor($sellerRef);
            $rows = $db->table($table)->where('seller_ref', $sellerRef)->where('status', 'rendered')
                ->orderBy('source_seq')->limit(max(1, $limit))->get();

            foreach ($rows as $row) {
                $summary['checked']++;
                $descriptor = [
                    'accountRef' => (string) ($row->billing_account_ref ?? ''),
                    'documentType' => (string) ($row->document_type ?? ''),
                    'legalDocumentRef' => (string) ($row->legal_document_ref ?? ''),
                    'economicRef' => (string) ($row->economic_ref ?? ''),
                ];
                $verification = $this->verifyAndPromoteIssuedDocument($sellerRef, $epoch, $descriptor, ((int) ($row->source_seq ?? 0)) + 1);
                if ($verification['promoted']) {
                    $summary['promoted']++;
                } elseif ($verification['error']) {
                    $summary['errors']++;
                    $summary['still_rendered']++;
                } else {
                    $summary['still_rendered']++;
                }
            }

            return $summary;
        });
    }

    /** @param array<string, mixed> $payload */
    public static function recordProviderDiscrepancy(
        ConnectionInterface $db,
        string $sellerRef,
        string $operationRef,
        array $payload,
        string $reason,
    ): void {
        $invoiceRef = (string) ($payload['invoice_ref'] ?? ('invoice:'.$operationRef));
        $billingAccount = (string) ($payload['billing_account_ref'] ?? 'unknown');
        $currency = (string) ($payload['currency'] ?? 'RUB');
        $table = self::tableName($db, 'bil_payment_reconcile_projections');
        $existing = $db->table($table)->where([
            'seller_ref' => $sellerRef, 'operation_ref' => $operationRef, 'invoice_ref' => $invoiceRef,
        ])->first();
        $nextSeq = $existing !== null ? max(1, (int) ($existing->source_seq ?? 0)) : 1;
        $values = [
            'billing_account_ref' => $billingAccount,
            'currency' => $currency,
            'has_open_discrepancy' => true,
            'evidence_ref' => 'discrepancy:'.$reason,
            'source_seq' => $nextSeq,
            'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP'),
        ];
        if ($existing === null) {
            $db->table($table)->insert([
                'seller_ref' => $sellerRef, 'operation_ref' => $operationRef, 'invoice_ref' => $invoiceRef,
            ] + $values);
        } else {
            $db->table($table)->where([
                'seller_ref' => $sellerRef, 'operation_ref' => $operationRef, 'invoice_ref' => $invoiceRef,
            ])->update($values);
        }
    }

    /** @param array<string, mixed> $input @return array{content_type: string, bytes: string, output_digest: string} */
    public static function renderRustDeterministicPdf(array $input, DateTimeImmutable $issuedAt): array
    {
        TransactionGuard::assertTx0();
        $documentType = (string) ($input['documentType'] ?? 'invoice');
        $title = match ($documentType) {
            'invoice' => 'Счёт на оплату',
            'act' => 'Акт оказанных услуг',
            'universal_transfer' => 'Универсальный передаточный документ',
            'credit_note' => 'Кредит-нота',
            'correction' => 'Корректировочный документ',
            default => 'Документ',
        };
        $pdf = new DeterministicPdf;
        $legalNumber = (string) ($input['legalNumber'] ?? $input['legalDocumentRef'] ?? '1');
        $heading = $title.' № '.$legalNumber;
        $pdf->paragraph($heading, 17);
        $pdf->paragraph($issuedAt->setTimezone(new DateTimeZone(self::DOCUMENT_TIME_OFFSET))->format('d.m.Y'));
        $pdf->space();
        $pdf->row([[261, 'Продавец'], [262, 'Покупатель']]);
        $pdf->row([
            [261, self::formatPartySnapshot((array) ($input['sellerSnapshot'] ?? []))],
            [262, self::formatPartySnapshot((array) ($input['buyerSnapshot'] ?? []))],
        ]);
        $pdf->space();
        $terms = (array) ($input['termsSnapshot'] ?? []);
        foreach (['kbk' => 'КБК', 'ikz' => 'ИКЗ', 'contractNumber' => 'Договор'] as $key => $caption) {
            if (is_string($terms[$key] ?? null)) {
                $pdf->paragraph($caption.' '.$terms[$key]);
            }
        }
        $currency = (string) ($input['currency'] ?? 'RUB');
        $taxSnapshot = (array) ($input['taxSnapshot'] ?? []);
        $taxLines = array_column((array) ($taxSnapshot['lines'] ?? []), null, 'lineRef');
        $pdf->row([[220, 'Товар или услуга'], [80, 'Количество'], [83, 'Код НДС'], [140, 'Сумма, '.$currency]]);
        foreach ((array) ($input['linesSnapshot'] ?? []) as $line) {
            $tax = $taxLines[$line['lineRef'] ?? ''] ?? [];
            $pdf->row([
                [220, (string) (($line['description'] ?? '') ?: ($line['componentRef'] ?? ''))],
                [80, (string) ($line['quantity'] ?? '')],
                [83, (string) ($tax['taxCode'] ?? $line['taxCode'] ?? '')],
                [140, self::formatRussianMoney((int) ($tax['grossMinor'] ?? $line['grossMinor'] ?? $line['netMinor'] ?? 0))],
            ]);
        }
        $pdf->space();
        $pdf->paragraph('Без налога '.self::formatRussianMoney((int) ($input['subtotalMinor'] ?? 0)).' '.$currency);
        $pdf->paragraph('НДС '.self::formatRussianMoney((int) ($input['taxMinor'] ?? 0)).' '.$currency);
        $pdf->paragraph('Итого '.self::formatRussianMoney((int) ($input['totalMinor'] ?? 0)).' '.$currency, 12);
        if (isset($taxSnapshot['noTaxReason'])) {
            $pdf->paragraph((string) $taxSnapshot['noTaxReason']);
        }
        if (isset($taxSnapshot['taxPolicyVersion'])) {
            $pdf->paragraph('Налоговая политика '.$taxSnapshot['taxPolicyVersion']);
        }
        if ($documentType === 'invoice' && ($qr = self::buildPaymentQr($input)) !== null) {
            $pdf->space();
            $pdf->qr($qr);
        }
        $documentId = substr(hash('sha256', (string) ($input['legalDocumentRef'] ?? $legalNumber)), 0, 32);
        $bytes = $pdf->bytes($heading, $issuedAt, $documentId);

        return [
            'content_type' => 'application/pdf',
            'bytes' => $bytes,
            'output_digest' => 'sha256:'.hash('sha256', $bytes),
        ];
    }

    /** @param ?list<string> $kinds @return array{seller_ref: string, leased: int, completed: int, blocked_outgoing: int, parked_stale_epoch: int, lease_lost: int, failed: int, tasks: list<array<string, mixed>>} */
    private function pollOnceScoped(string $sellerRef, ?array $kinds, ?int $maxTasks, ?int $leaseTtlSeconds, ?int $authorityEpoch): array
    {
        $effectiveKinds = $kinds ?? $this->config->spiKinds;
        $effectiveMax = $maxTasks ?? $this->config->spiMaxTasks;
        $effectiveTtl = $leaseTtlSeconds ?? $this->config->spiLeaseTtlSeconds;
        $currentEpoch = $authorityEpoch ?? $this->config->authorityEpochFor($sellerRef);
        $stats = [
            'seller_ref' => $sellerRef, 'leased' => 0, 'completed' => 0, 'blocked_outgoing' => 0,
            'parked_stale_epoch' => 0, 'lease_lost' => 0, 'failed' => 0, 'tasks' => [],
        ];
        $leasedAt = $this->nowSeconds();
        try {
            $leaseResponse = $this->execution->leaseHostTasks($sellerRef, $effectiveKinds, $effectiveMax, $effectiveTtl, $currentEpoch);
        } catch (ProblemException $e) {
            if ($this->isStaleEpochProblem($e)) {
                $stats['parked_stale_epoch']++;
                $stats['tasks'][] = ['task_id' => null, 'status' => 'parked_stale_epoch', 'problem_code' => $e->problemCode];

                return $stats;
            }
            throw $e;
        }
        $tasks = $leaseResponse['tasks'] ?? $leaseResponse['receipt']['tasks'] ?? [];
        if (! is_array($tasks)) {
            return $stats;
        }
        $leaseSeq = BilliumRustPaymentFacade::extractJournalSeq($leaseResponse);
        $stats['leased'] = count($tasks);
        foreach ($tasks as $task) {
            if (! is_array($task)) {
                continue;
            }
            if (! isset($task['journal_seq']) && $leaseSeq >= 1) {
                $task['journal_seq'] = $leaseSeq;
            }
            $outcome = $this->processTask($sellerRef, $currentEpoch, $task, $leasedAt, $effectiveTtl);
            $stats['tasks'][] = $outcome;
            match ($outcome['status']) {
                'completed' => $stats['completed']++,
                'blocked_outgoing_disabled', 'blocked_shadow_only' => $stats['blocked_outgoing']++,
                'parked_stale_epoch' => $stats['parked_stale_epoch']++,
                'lease_expired', 'lease_lost' => $stats['lease_lost']++,
                default => $stats['failed']++,
            };
        }

        return $stats;
    }

    /** @param array<string, mixed> $task @return array<string, mixed> */
    private function processTask(string $sellerRef, int $currentEpoch, array $task, float $leasedAt, int $leaseTtlSeconds): array
    {
        $taskId = (string) ($task['task_id'] ?? '');
        $kind = (string) ($task['kind'] ?? '');
        $leaseToken = (string) ($task['lease_token'] ?? '');
        $taskState = (string) ($task['state'] ?? 'leased');
        $taskEpoch = isset($task['authority_epoch']) ? (int) $task['authority_epoch'] : $currentEpoch;
        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];

        if ($taskState === 'parked_stale_epoch' || $taskEpoch < $currentEpoch) {
            return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'parked_stale_epoch', 'task_epoch' => $taskEpoch, 'current_epoch' => $currentEpoch];
        }
        if ($kind === 'dispatch_payment') {
            if ($this->isShadowOriginatedTask($sellerRef, $payload)) {
                return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'blocked_shadow_only', 'dispatched' => false];
            }
            if (! $this->config->canDispatchOutgoingPayments()) {
                return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'blocked_outgoing_disabled', 'dispatched' => false];
            }
        }

        $leaseState = [
            'token' => $leaseToken,
            'deadline' => $this->computeTaskDeadline($task, $leasedAt, $leaseTtlSeconds),
            'lost_status' => null,
            'problem_code' => null,
        ];
        $guardLease = function (float $minRequiredSeconds) use ($sellerRef, $taskId, $currentEpoch, $leaseTtlSeconds, &$leaseState): void {
            $check = $this->ensureLeaseValid($sellerRef, $taskId, $leaseState['token'], $currentEpoch, $leaseState['deadline'], $leaseTtlSeconds, $minRequiredSeconds);
            $leaseState['token'] = $check['lease_token'];
            $leaseState['deadline'] = $check['deadline'];
            if ($check['status'] !== 'valid') {
                $leaseState['lost_status'] = $check['status'];
                $leaseState['problem_code'] = $check['problem_code'] ?? null;
                throw new RuntimeException('__edufy_spi_lease_abort__:'.$check['status']);
            }
        };

        try {
            $guardLease(min(self::MIN_OPERATION_LEASE_SECONDS, max(1.0, $leaseTtlSeconds * 0.5)));
            $result = match ($kind) {
                'dispatch_payment' => $this->handleDispatchPayment($sellerRef, $currentEpoch, $task, $guardLease),
                'render_document' => $this->handleRenderDocument($sellerRef, $task, $guardLease),
                'fiscalize' => $this->handleFiscalize($sellerRef, $currentEpoch, $task, $guardLease),
                default => throw new DomainException("Unsupported Billium-Rust Host SPI task kind '{$kind}'."),
            };
            if ($kind === 'dispatch_payment' && empty($result['_already_persisted'])) {
                $this->persistVerifiedDispatchResult($sellerRef, $payload, $result);
            }
            unset($result['_already_persisted']);
            $guardLease(min((float) $this->config->spiLeaseRenewMarginSeconds, max(1.0, $leaseTtlSeconds * 0.5)));
        } catch (RuntimeException $e) {
            if ($leaseState['lost_status'] !== null && str_starts_with($e->getMessage(), '__edufy_spi_lease_abort__:')) {
                return ['task_id' => $taskId, 'kind' => $kind, 'status' => (string) $leaseState['lost_status'], 'problem_code' => $leaseState['problem_code']];
            }

            return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'failed', 'error' => $e->getMessage()];
        } catch (DomainException|LogicException $e) {
            return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'failed', 'error' => $e->getMessage()];
        }

        try {
            $completion = $this->execution->completeHostTask(
                $sellerRef,
                $taskId,
                $leaseState['token'],
                $result,
                $currentEpoch,
                BilliumRustPaymentFacade::commandKey($taskId, 'complete_host_task'),
                is_string($task['causation_ref'] ?? null) ? $task['causation_ref'] : null,
            );
        } catch (ProblemException $e) {
            if ($this->isStaleEpochProblem($e)) {
                return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'parked_stale_epoch', 'problem_code' => $e->problemCode];
            }
            if ($this->isLeaseLostProblem($e)) {
                return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'lease_lost', 'problem_code' => $e->problemCode];
            }
            throw $e;
        } catch (ConnectionException|RequestException $e) {
            if ($kind === 'render_document' && is_array($result['legalDocument'] ?? null)) {
                $recovered = $this->verifyAndPromoteIssuedDocument($sellerRef, $currentEpoch, $result['legalDocument'], max(1, ((int) ($task['journal_seq'] ?? 0)) + 1));
                if ($recovered['promoted']) {
                    return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'completed', 'result' => $result, 'recovered_from_documents_stream' => true, 'issued_seq' => $recovered['issued_seq']];
                }
            }

            return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'failed', 'error' => 'Host task completion acknowledgement lost: '.$e->getMessage(), 'completion_uncertain' => true];
        }

        $completionState = (string) ($completion['state'] ?? $completion['receipt']['state'] ?? '');
        if ($completionState === 'parked_stale_epoch') {
            return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'parked_stale_epoch'];
        }
        $completionTaskId = $completion['task_id'] ?? $completion['receipt']['task_id'] ?? null;
        $completionSeq = BilliumRustPaymentFacade::extractJournalSeq($completion);
        $confirmed = $completionState === 'completed' && $completionTaskId === $taskId;
        if ($kind === 'dispatch_payment') {
            $fact = $completion['payment_journal_seq'] ?? null;
            $corroborated = $completion['corroborated'] ?? null;
            $confirmed = is_bool($corroborated) && is_string($fact) && (string) (int) $fact === $fact && (int) $fact > 0
                && ($corroborated ? (int) $fact < $completionSeq : (int) $fact === $completionSeq);
        }
        if (! $confirmed || ($completion['seller_ref'] ?? null) !== $sellerRef || $completionSeq < 1) {
            return ['task_id' => $taskId, 'kind' => $kind, 'status' => 'failed', 'error' => 'Host task completion lacked affirmative matching state.', 'completion' => $completion];
        }
        if ($kind === 'dispatch_payment') {
            $this->advanceAcquisitionMinSeq($sellerRef, $payload, $completionSeq);
        }
        $out = ['task_id' => $taskId, 'kind' => $kind, 'status' => 'completed', 'result' => $result, 'completion' => $completion];
        if ($kind === 'render_document' && is_array($result['legalDocument'] ?? null)) {
            $out['document_issued'] = $this->verifyAndPromoteIssuedDocument($sellerRef, $currentEpoch, $result['legalDocument'], $completionSeq)['promoted'];
        }

        return $out;
    }

    /** @param array<string, mixed> $task @param Closure(float): void $guardLease @return array<string, mixed> */
    private function handleDispatchPayment(string $sellerRef, int $currentEpoch, array $task, Closure $guardLease): array
    {
        if (! $this->config->canDispatchOutgoingPayments()) {
            throw new LogicException('Real outgoing payment dispatch is forbidden unless BILLING_ENGINE=rust and outgoing_enabled=true.');
        }
        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        if ($this->isShadowOriginatedTask($sellerRef, $payload)) {
            throw new LogicException('Shadow-originated tasks can never execute real PSP dispatch.');
        }
        $executionId = $payload['execution_id'] ?? null;
        if (! is_string($executionId) || preg_match('/\A[!-~]{1,64}\z/', $executionId) !== 1) {
            throw new DomainException('dispatch_payment task payload requires execution_id matching YooKassa Idempotence-Key constraint.');
        }
        $headers = ['Idempotence-Key' => $executionId, 'Idempotency-Key' => $executionId];
        if ($this->paymentDispatcher !== null) {
            return ($this->paymentDispatcher)($task, $executionId, $headers);
        }
        $egress = $this->egress ?? throw new LogicException('ProviderHttpEgress is required for dispatch_payment.');
        TransactionGuard::assertTx0();
        $provider = (string) ($payload['provider'] ?? $this->config->defaultProvider);
        $operationKind = (string) ($payload['operation_kind'] ?? 'charge');
        $amountMinor = isset($payload['amount_minor']) && is_numeric($payload['amount_minor']) ? (int) $payload['amount_minor'] : 0;
        $currency = (string) ($payload['currency'] ?? '');
        if ($provider !== 'yookassa' || ! in_array($operationKind, ['charge', 'refund'], true) || $amountMinor <= 0 || $currency !== 'RUB') {
            throw new DomainException('Invalid YooKassa dispatch parameters.');
        }
        [$localRow, $localReplay] = $this->verifyLocalAdmission($sellerRef, $currentEpoch, $payload, $operationKind, $executionId, $amountMinor, $currency);
        if (is_array($localReplay['verified_dispatch'] ?? null) && is_string($localRow['external_payment_ref'] ?? null)) {
            $vd = $localReplay['verified_dispatch'];

            return [
                '_already_persisted' => true,
                'provider' => $provider,
                'execution_id' => $executionId,
                'external_payment_ref' => (string) $localRow['external_payment_ref'],
                'action' => $operationKind === 'refund' ? 'refund' : 'execute',
                'outcome' => ($vd['provider_status'] ?? '') === 'succeeded' ? 'confirmed' : (($vd['provider_status'] ?? '') === 'canceled' ? 'declined' : 'pending'),
                'money' => ['minor' => (string) $amountMinor, 'currency' => $currency],
            ];
        }
        if ($this->dispatchAuthorizer !== null) {
            ($this->dispatchAuthorizer)($sellerRef, $payload, $operationKind);
        }
        $auth = $this->resolveMerchantAuth($sellerRef, $provider, $operationKind, $payload);
        $amountValue = bcdiv((string) $amountMinor, '100', 2);
        $yooKassa = new YooKassaClient($egress);
        if ($operationKind === 'refund') {
            $opRef = (string) ($payload['refund_ref'] ?? $payload['operation_ref'] ?? '');
            $origRef = (string) ($payload['original_payment_ref'] ?? '');
            $this->verifyRefundFreezeForDispatch($sellerRef, $payload, $localReplay, $amountMinor);
            $origProviderId = $this->resolveOriginalProviderPaymentId($sellerRef, $origRef)
                ?? throw new DomainException("Original YooKassa payment ID unavailable for '{$origRef}'.");
            $path = 'refunds';
            $body = [
                'amount' => ['value' => $amountValue, 'currency' => $currency],
                'payment_id' => $origProviderId,
                'metadata' => ['operation' => $opRef, 'original_operation' => $origRef, 'execution_id' => $executionId, 'seller_ref' => $sellerRef, 'kind' => 'refund'],
            ];
        } else {
            $opRef = (string) ($payload['operation_ref'] ?? $payload['payment_ref'] ?? '');
            $returnUrl = (string) ($auth['returnUrl'] ?? $this->config->returnUrl);
            if ($returnUrl === '' || ! filter_var($returnUrl, FILTER_VALIDATE_URL)) {
                throw new DomainException('YooKassa charge dispatch requires a valid return_url.');
            }
            $path = 'payments';
            $body = [
                'amount' => ['value' => $amountValue, 'currency' => $currency],
                'capture' => true,
                'payment_method_data' => ['type' => (string) ($auth['method'] ?? $this->config->defaultPaymentMethod)],
                'confirmation' => ['type' => 'redirect', 'return_url' => $returnUrl],
                'metadata' => ['operation' => $opRef, 'order_ref' => (string) ($payload['order_ref'] ?? ''), 'execution_id' => $executionId, 'seller_ref' => $sellerRef, 'kind' => 'charge'],
            ];
        }
        $this->claimAcquisitionForDispatch($sellerRef, $localRow, $localReplay, $executionId, (string) ($task['task_id'] ?? $executionId));
        $guardLease(self::MIN_OPERATION_LEASE_SECONDS);
        $raw = $yooKassa->post($path, $auth, $body, $executionId);
        $providerId = (string) ($raw['id'] ?? '');
        $status = (string) ($raw['status'] ?? '');
        $money = YooKassaClient::parseMoney($raw['amount'] ?? null);
        if ($providerId === '' || ! $money['ok'] || $money['amount_minor'] !== $amountMinor || $money['currency'] !== $currency
            || ! in_array($status, ['pending', 'waiting_for_capture', 'succeeded', 'canceled'], true)) {
            $db = $this->dbOrNull();
            if ($db !== null) {
                self::recordProviderDiscrepancy($db, $sellerRef, $opRef, $payload, 'provider_response_mismatch');
            }
            throw new DomainException('Provider response verification failed.');
        }

        return [
            'provider' => $provider,
            'execution_id' => $executionId,
            'external_payment_ref' => $providerId,
            'provider_status' => $status,
            'action' => $operationKind === 'refund' ? 'refund' : 'execute',
            'outcome' => $status === 'succeeded' ? 'confirmed' : ($status === 'canceled' ? 'declined' : 'pending'),
            'money' => ['minor' => (string) $amountMinor, 'currency' => $currency],
            'confirmation_url' => is_string($raw['confirmation']['confirmation_url'] ?? null) ? $raw['confirmation']['confirmation_url'] : null,
        ];
    }

    /** @param array<string, mixed> $task @param Closure(float): void $guardLease @return array<string, mixed> */
    private function handleRenderDocument(string $sellerRef, array $task, Closure $guardLease): array
    {
        if ($this->documentRenderer !== null) {
            return ($this->documentRenderer)($task);
        }
        $vault = $this->vault ?? throw new LogicException('HttpDocumentVaultClient is required for render_document.');
        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        $docInput = is_array($payload['document'] ?? null) ? $payload['document'] : $payload;
        $issuedAt = new DateTimeImmutable((string) ($docInput['issuedAt'] ?? 'now'), new DateTimeZone('UTC'));
        $guardLease(self::MIN_OPERATION_LEASE_SECONDS);
        $artifact = self::renderRustDeterministicPdf($docInput, $issuedAt);
        $bytes = $artifact['bytes'];
        $size = strlen($bytes);
        $sha = hash('sha256', $bytes);
        $legalDocRef = (string) ($docInput['legalDocumentRef'] ?? ('doc:'.($task['task_id'] ?? $sha)));
        $billingAccount = (string) ($docInput['billingAccountRef'] ?? $payload['billing_account_ref'] ?? '');
        $invoiceRef = (string) ($docInput['invoiceRef'] ?? $payload['invoice_ref'] ?? $legalDocRef);
        $category = (string) ($docInput['documentType'] ?? 'invoice');
        $year = (int) $issuedAt->format('Y');
        $env = $this->config->environment;
        [$scopeType, $scopeId] = self::resolveVaultScope($sellerRef, (array) ($docInput['termsSnapshot'] ?? []));
        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($docInput['legalNumber'] ?? 'invoice').'-'.substr($sha, 0, 16).'.pdf');
        $holdUntil = (new DateTimeImmutable(sprintf('%d-12-31T23:59:59.000000Z', $year + 5), new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        $credential = (string) ($this->config->filesActorCredential ?? getenv('COMMERCE_FILES_ACTOR_CREDENTIAL'));
        $correlation = CallContext::uuid();
        $storePayload = [
            'drive_profile' => 'billing-legal-docs',
            'folder_path' => '/'.$env.'/'.$year.'/'.$category,
            'filename' => $filename,
            'content_type' => 'application/pdf',
            'document_category' => $category,
            'reporting_year' => $year,
            'legal_hold' => ['reason' => 'statutory_accounting_402fz', 'requested_until' => $holdUntil],
            'properties' => ['seller_ref' => $sellerRef, 'environment' => $env, 'owner_ref' => $billingAccount, 'legal_document_ref' => $legalDocRef],
            'expected_sha256' => $sha,
        ];
        if ($size <= self::FILES_INLINE_LIMIT_BYTES && $size <= self::FILES_MAX_BYTES) {
            $storePayload['content_base64'] = base64_encode($bytes);
        } else {
            $guardLease(self::MIN_OPERATION_LEASE_SECONDS);
            $storePayload['staged_upload_id'] = $vault->upload([
                'drive_profile' => 'billing-legal-docs', 'owner_ref' => $billingAccount,
                'filename' => $filename, 'content_type' => 'application/pdf',
                'total_size_bytes' => $size, 'expected_sha256' => $sha,
            ], $bytes, new CallContext(CallContext::uuid(), $correlation, ['type' => $scopeType, 'owner' => 'files', 'id' => $scopeId, 'purpose' => 'documents.uploads.init.'.$env], $credential),
                static fn () => $guardLease(self::MIN_OPERATION_LEASE_SECONDS));
        }
        $guardLease(self::MIN_OPERATION_LEASE_SECONDS);
        $stored = HttpDocumentVaultClient::result($vault->call('files.documents.store_immutable', $storePayload,
            new CallContext(Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy:files:store:'.$sellerRef.':'.$legalDocRef.':'.$sha)->toString(), $correlation,
                ['type' => $scopeType, 'owner' => 'files', 'id' => $scopeId, 'purpose' => 'documents.store_immutable.'.$env], $credential)));
        $vaulterFileRef = 'vaulter:'.$stored['node_id'].':'.$stored['revision_id'].':'.$stored['blob_ref'];
        $this->persistDocumentProjection($sellerRef, $legalDocRef, $billingAccount, $invoiceRef, $category, (string) ($docInput['currency'] ?? 'RUB'), (int) ($docInput['totalMinor'] ?? 0), $vaulterFileRef, $artifact['output_digest'], max(1, (int) ($task['journal_seq'] ?? 1)));

        return [
            'vaulter_file_ref' => $vaulterFileRef,
            'pdf_sha256' => $artifact['output_digest'],
            'size_bytes' => $size,
            'renderer' => self::RENDERER_LABEL,
            'legalDocument' => ['accountRef' => $billingAccount, 'documentType' => $category, 'legalDocumentRef' => $legalDocRef, 'economicRef' => $invoiceRef],
        ];
    }

    /** @param array<string, mixed> $task @param Closure(float): void $guardLease @return array<string, mixed> */
    private function handleFiscalize(string $sellerRef, int $currentEpoch, array $task, Closure $guardLease): array
    {
        if ($this->fiscalizer !== null) {
            return ($this->fiscalizer)($task);
        }
        $atol = $this->atol ?? throw new LogicException('AtolFiscalClient is required for fiscalize host tasks.');
        TransactionGuard::assertTx0();
        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        if ($this->fiscalContextResolver === null) {
            throw new DomainException('Fiscal context resolver is required for Rust-only ATOL fiscalization.');
        }
        $ctx = ($this->fiscalContextResolver)($sellerRef, $payload);
        $guardLease(self::MIN_OPERATION_LEASE_SECONDS);
        $run = fn (): array => $ctx['provider_receipt_id'] !== null
            ? $atol->findReceipt($this->config->environment, $ctx['external_id'], $ctx['provider_receipt_id'], $ctx['auth'])
            : $atol->registerReceipt(
                $this->config->environment,
                $ctx['external_id'],
                $ctx['receipt_kind'],
                $ctx['amount_minor'],
                $ctx['currency'],
                new DateTimeImmutable('now', new DateTimeZone('UTC')),
                $ctx['document'],
                $ctx['auth'],
                $ctx['basis'] ?? [],
            );
        $outcome = $this->egress !== null ? $this->egress->withBeforeRequestHook(static fn () => $guardLease(self::MIN_OPERATION_LEASE_SECONDS), $run) : $run();
        if (! in_array($outcome['state'], ['registered', 'submitted'], true) || ! is_string($outcome['provider_receipt_id'])) {
            throw new DomainException('Fiscal receipt submission not durably confirmed (state='.$outcome['state'].').');
        }

        return [
            'driver_id' => 'atol',
            'contract_version' => $atol->contractVersion(),
            'external_id' => $ctx['external_id'],
            'provider_receipt_id' => $outcome['provider_receipt_id'],
            'fiscal_document_number' => $outcome['fiscal_document_number'],
            'status' => $outcome['state'],
        ];
    }

    /** @param array<string, mixed> $payload @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function verifyLocalAdmission(string $sellerRef, int $currentEpoch, array $payload, string $kind, string $executionId, int $amountMinor, string $currency): array
    {
        $db = $this->dbOrNull() ?? throw new LogicException('Database connection required for dispatch admission.');
        $opRef = $kind === 'refund' ? (string) ($payload['refund_ref'] ?? $payload['operation_ref'] ?? '') : (string) ($payload['operation_ref'] ?? $payload['payment_ref'] ?? '');
        $row = $db->table(self::tableName($db, 'bil_acquisitions'))->where(['seller_ref' => $sellerRef, 'payment_ref' => $opRef])->first();
        if ($row === null) {
            throw new DomainException("Missing local acquisition row for '{$opRef}'.");
        }
        $data = (array) $row;
        $replay = BilliumRustPaymentFacade::decodeReplayPayload($data['replay_payload'] ?? []);
        if (! empty($data['shadow_only']) || ! empty($replay['shadow_only'])
            || (int) ($data['authority_epoch'] ?? 0) !== $currentEpoch
            || (string) ($replay['execution_id'] ?? '') !== $executionId
            || (int) ($replay['amount_minor'] ?? 0) !== $amountMinor
            || (string) ($replay['currency'] ?? '') !== $currency) {
            throw new DomainException("Local admission mismatch for '{$opRef}'.");
        }

        return [$data, $replay];
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $replay */
    private function claimAcquisitionForDispatch(string $sellerRef, array $row, array $replay, string $executionId, string $taskId): void
    {
        $db = $this->dbOrNull() ?? throw new LogicException('Database connection required for dispatch claim.');
        $replay['dispatch_claim'] = [
            'status' => 'active',
            'task_id' => $taskId,
            'execution_id' => $executionId,
            'claimed_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP'),
        ];
        $updated = $db->table(self::tableName($db, 'bil_acquisitions'))
            ->where('acquisition_id', $row['acquisition_id'])
            ->where('seller_ref', $sellerRef)
            ->where('version', (int) $row['version'])
            ->whereIn('state', ['admitted', 'dispatched'])
            ->update([
                'state' => 'dispatched',
                'execution_id' => $executionId,
                'version' => (int) $row['version'] + 1,
                'replay_payload' => json_encode($replay, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP'),
            ]);
        if ($updated !== 1) {
            throw new DomainException('Acquisition dispatch claim superseded.');
        }
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $result */
    private function persistVerifiedDispatchResult(string $sellerRef, array $payload, array $result): void
    {
        if ($this->dispatchResultPersister !== null) {
            $opRef = (string) ($payload['refund_ref'] ?? $payload['operation_ref'] ?? $payload['payment_ref'] ?? '');
            ($this->dispatchResultPersister)($sellerRef, $opRef, $result, 0);

            return;
        }
        $db = $this->dbOrNull();
        if ($db === null) {
            return;
        }
        $opRef = (string) ($payload['refund_ref'] ?? $payload['operation_ref'] ?? $payload['payment_ref'] ?? '');
        $row = $db->table(self::tableName($db, 'bil_acquisitions'))->where(['seller_ref' => $sellerRef, 'payment_ref' => $opRef])->first();
        if ($row === null) {
            return;
        }
        $replay = BilliumRustPaymentFacade::decodeReplayPayload($row->replay_payload ?? []);
        $replay['verified_dispatch'] = [
            'external_payment_ref' => $result['external_payment_ref'] ?? null,
            'execution_id' => $result['execution_id'] ?? null,
            'provider_status' => $result['provider_status'] ?? 'pending',
            'verified_amount_minor' => isset($result['money']['minor']) ? (int) $result['money']['minor'] : null,
            'verified_currency' => $result['money']['currency'] ?? null,
        ];
        $db->table(self::tableName($db, 'bil_acquisitions'))->where('acquisition_id', $row->acquisition_id)->update([
            'external_payment_ref' => $result['external_payment_ref'] ?? null,
            'confirmation_url' => $result['confirmation_url'] ?? null,
            'replay_payload' => json_encode($replay, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP'),
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function advanceAcquisitionMinSeq(string $sellerRef, array $payload, int $completionSeq): void
    {
        $db = $this->dbOrNull();
        if ($db === null) {
            return;
        }
        $opRef = (string) ($payload['refund_ref'] ?? $payload['operation_ref'] ?? $payload['payment_ref'] ?? '');
        if ($opRef === '') {
            return;
        }
        $db->table(self::tableName($db, 'bil_acquisitions'))
            ->where(['seller_ref' => $sellerRef, 'payment_ref' => $opRef])
            ->where('min_required_seq', '<', $completionSeq)
            ->update(['min_required_seq' => $completionSeq]);
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $localReplay */
    private function verifyRefundFreezeForDispatch(string $sellerRef, array $payload, array $localReplay, int $amountMinor): void
    {
        if ($this->refundFreezeVerifier !== null) {
            ($this->refundFreezeVerifier)($sellerRef, $payload);

            return;
        }
        $token = (string) ($localReplay['freeze_token'] ?? '');
        $db = $this->dbOrNull();
        if ($token === '' || $db === null) {
            throw new DomainException('Refund dispatch requires a verified Tariffler grant freeze.');
        }
        $freeze = $db->table('trf_grant_freezes')->where(['id' => $token, 'space_id' => config('tariffler.space_id'), 'state' => 'frozen', 'reason' => 'checkout_refund'])->first();
        if ($freeze === null) {
            throw new DomainException('Tariffler refund freeze is missing or inactive.');
        }
        $ref = TarifflerRef::fromKey((string) $freeze->evidence_ref);
        if ($ref->externalId !== (string) ($payload['refund_ref'] ?? '') || (int) $freeze->amount_minor < $amountMinor) {
            throw new DomainException('Tariffler refund freeze mismatch.');
        }
    }

    private function resolveOriginalProviderPaymentId(string $sellerRef, string $originalPaymentRef): ?string
    {
        if ($this->originalPaymentLookup !== null) {
            return ($this->originalPaymentLookup)($sellerRef, $originalPaymentRef);
        }
        $db = $this->dbOrNull();
        if ($db === null) {
            return null;
        }
        $value = $db->table(self::tableName($db, 'bil_acquisitions'))
            ->where(['seller_ref' => $sellerRef, 'payment_ref' => $originalPaymentRef])
            ->value('external_payment_ref');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param array<string, mixed> $payload @return array{shopId: string, secretKey: string, returnUrl?: string, method?: string} */
    private function resolveMerchantAuth(string $sellerRef, string $provider, string $operationKind, array $payload): array
    {
        if ($this->merchantAuthResolver !== null) {
            return ($this->merchantAuthResolver)($sellerRef, $provider, $operationKind, $payload);
        }
        if ($this->credentials === null) {
            throw new DomainException('HostAuthorityCredentials required to resolve merchant credentials.');
        }
        $claims = $this->credentials->claims('merchant-auth', [$this->config->installationRef, $sellerRef, $provider, $operationKind]);

        return [
            'shopId' => (string) ($claims['shopId'] ?? ''),
            'secretKey' => (string) ($claims['secretKey'] ?? ''),
            'returnUrl' => is_string($claims['returnUrl'] ?? null) ? $claims['returnUrl'] : $this->config->returnUrl,
            'method' => is_string($claims['method'] ?? null) ? $claims['method'] : $this->config->defaultPaymentMethod,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function isShadowOriginatedTask(string $sellerRef, array $payload): bool
    {
        if (! empty($payload['shadow_only'])) {
            return true;
        }
        $db = $this->dbOrNull();
        $opRef = (string) ($payload['refund_ref'] ?? $payload['operation_ref'] ?? $payload['payment_ref'] ?? '');
        if ($db === null || $opRef === '') {
            return false;
        }

        return $db->table(self::tableName($db, 'bil_acquisitions'))
            ->where(['seller_ref' => $sellerRef, 'payment_ref' => $opRef, 'shadow_only' => true])
            ->exists();
    }

    private function persistDocumentProjection(
        string $sellerRef,
        string $legalDocRef,
        string $billingAccountRef,
        string $economicRef,
        string $docType,
        string $currency,
        int $totalMinor,
        string $vaulterFileRef,
        string $pdfSha256,
        int $sourceSeq,
    ): void {
        $db = $this->dbOrNull();
        if ($db === null) {
            return;
        }
        $table = self::tableName($db, 'bil_document_projections');
        $key = ['seller_ref' => $sellerRef, 'legal_document_ref' => $legalDocRef];
        $values = [
            'billing_account_ref' => $billingAccountRef,
            'economic_ref' => $economicRef,
            'document_type' => $docType,
            'status' => 'rendered',
            'currency' => $currency,
            'total_minor' => $totalMinor,
            'vaulter_file_ref' => $vaulterFileRef,
            'pdf_sha256' => $pdfSha256,
            'source_seq' => $sourceSeq,
            'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP'),
        ];
        if ($db->table($table)->where($key)->exists()) {
            $db->table($table)->where($key)->update($values);
        } else {
            $db->table($table)->insert($key + $values);
        }
    }

    /** @param array<string, mixed> $descriptor @return array{promoted: bool, error: bool, issued_seq: ?int} */
    private function verifyAndPromoteIssuedDocument(string $sellerRef, int $epoch, array $descriptor, int $minSeq): array
    {
        if ($this->documents === null) {
            return ['promoted' => false, 'error' => false, 'issued_seq' => null];
        }
        try {
            $resp = $this->documents->listLegalDocuments($sellerRef, $epoch, (string) $descriptor['accountRef'], [], max(0, $minSeq - 1), 50);
            foreach ((array) ($resp['items'] ?? $resp['documents'] ?? []) as $item) {
                if (($item['legalDocumentRef'] ?? $item['legal_document_ref'] ?? null) === $descriptor['legalDocumentRef']) {
                    $db = $this->dbOrNull();
                    if ($db !== null) {
                        $db->table(self::tableName($db, 'bil_document_projections'))
                            ->where(['seller_ref' => $sellerRef, 'legal_document_ref' => $descriptor['legalDocumentRef']])
                            ->update(['status' => 'issued', 'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP')]);
                    }

                    return ['promoted' => true, 'error' => false, 'issued_seq' => BilliumRustPaymentFacade::extractJournalSeq($resp)];
                }
            }

            return ['promoted' => false, 'error' => false, 'issued_seq' => null];
        } catch (Throwable) {
            return ['promoted' => false, 'error' => true, 'issued_seq' => null];
        }
    }

    /** @param array<string, mixed> $task */
    private function computeTaskDeadline(array $task, float $leasedAt, int $leaseTtlSeconds): float
    {
        $ttl = isset($task['lease_ttl_sec']) && is_numeric($task['lease_ttl_sec']) ? (float) $task['lease_ttl_sec'] : (float) $leaseTtlSeconds;

        return $leasedAt + max(1.0, $ttl - self::LEASE_CLOCK_SKEW_SECONDS);
    }

    /** @return array{status: string, lease_token: string, deadline: float, problem_code?: string} */
    private function ensureLeaseValid(string $sellerRef, string $taskId, string $leaseToken, int $epoch, float $deadline, int $leaseTtlSeconds, float $minRequiredSeconds): array
    {
        $now = $this->nowSeconds();
        if (($deadline - $now) >= $minRequiredSeconds) {
            return ['status' => 'valid', 'lease_token' => $leaseToken, 'deadline' => $deadline];
        }
        $renewStarted = $now;
        try {
            $resp = $this->execution->heartbeatHostTask($sellerRef, $taskId, $leaseToken, $epoch);
            $nextToken = (string) ($resp['lease_token'] ?? $leaseToken);

            return ['status' => 'valid', 'lease_token' => $nextToken, 'deadline' => $renewStarted + max(1.0, $leaseTtlSeconds - self::LEASE_CLOCK_SKEW_SECONDS)];
        } catch (ProblemException $e) {
            if ($this->isStaleEpochProblem($e)) {
                return ['status' => 'parked_stale_epoch', 'lease_token' => $leaseToken, 'deadline' => $deadline, 'problem_code' => $e->problemCode];
            }

            return ['status' => 'lease_lost', 'lease_token' => $leaseToken, 'deadline' => $deadline, 'problem_code' => $e->problemCode];
        }
    }

    /** @param Closure(): mixed $callback */
    private function runInSellerFrame(string $sellerRef, Closure $callback): mixed
    {
        if ($this->tenant === null) {
            return $callback();
        }
        $state = $this->tenant->current();
        if ($state->kind === ContextKind::Active || $state->kind === ContextKind::Central) {
            return $callback();
        }

        return $this->tenant->run(SellerTenantSelection::forSeller($sellerRef), new Purpose('billing:billium-spi-worker'), static fn () => $callback());
    }

    /** @param array<string, mixed> $party */
    private static function formatPartySnapshot(array $party): string
    {
        $lines = [];
        foreach (['legalName' => 'Наименование', 'taxId' => 'ИНН', 'kpp' => 'КПП', 'legalAddress' => 'Адрес', 'bankName' => 'Банк', 'bik' => 'БИК', 'accountNumber' => 'Расчётный счёт'] as $key => $caption) {
            if (is_string($party[$key] ?? null) && $party[$key] !== '') {
                $lines[] = $caption.' '.$party[$key];
            }
        }

        return implode("\n", $lines);
    }

    private static function formatRussianMoney(int $minor): string
    {
        return ($minor < 0 ? '-' : '').sprintf('%d,%02d', abs(intdiv($minor, 100)), abs($minor % 100));
    }

    /** @param array<string, mixed> $input @return list<list<bool>>|null */
    private static function buildPaymentQr(array $input): ?array
    {
        $seller = (array) ($input['sellerSnapshot'] ?? []);
        $fields = [
            'Name' => $seller['legalName'] ?? null,
            'PersonalAcc' => $seller['treasuryAccount'] ?? $seller['accountNumber'] ?? null,
            'BankName' => $seller['bankName'] ?? null,
            'BIC' => $seller['bik'] ?? null,
            'CorrespAcc' => $seller['eksAccountNumber'] ?? $seller['corrAccount'] ?? null,
            'PayeeINN' => $seller['taxId'] ?? null,
            'Sum' => (string) ($input['totalMinor'] ?? 0),
            'Purpose' => 'Оплата по счёту '.($input['legalNumber'] ?? ''),
        ];
        foreach (['Name', 'PersonalAcc', 'BankName', 'BIC', 'CorrespAcc'] as $required) {
            if (trim((string) $fields[$required]) === '') {
                return null;
            }
        }
        $data = ['ST00012'];
        foreach ($fields as $key => $value) {
            if ($value !== null && trim((string) $value) !== '') {
                $data[] = $key.'='.str_replace(['|', "\r", "\n"], ' ', (string) $value);
            }
        }

        return (new QRCode)->addByteSegment(implode('|', $data))->getQRMatrix()->getMatrix(true);
    }

    /** @param array<string, mixed> $terms @return array{0: string, 1: string} */
    private static function resolveVaultScope(string $sellerRef, array $terms): array
    {
        if (preg_match('/\Aseller:(school|ministry):(.+)\z/', $sellerRef, $parts) === 1 && Str::isUuid($parts[2])) {
            return [$parts[1], strtolower($parts[2])];
        }
        $type = (string) ($terms['scopeType'] ?? 'school');
        $id = (string) ($terms['scopeId'] ?? '');
        if (! in_array($type, ['school', 'ministry'], true) || ! Str::isUuid($id)) {
            throw new DomainException('Frozen school or ministry scope is required for document custody.');
        }

        return [$type, strtolower($id)];
    }

    private function nowSeconds(): float
    {
        return $this->clock !== null ? ($this->clock)() : microtime(true);
    }

    private function dbOrNull(): ?ConnectionInterface
    {
        if ($this->db !== null) {
            return $this->db;
        }

        return function_exists('app') && app()->bound('db') ? app('db')->connection($this->config->connection) : null;
    }

    private static function tableName(ConnectionInterface $db, string $base): string
    {
        return $db->getDriverName() === 'sqlite' ? $base : 'commerce.'.$base;
    }

    private function isStaleEpochProblem(ProblemException $e): bool
    {
        return in_array($e->problemCode, self::STALE_EPOCH_CODES, true)
            || ($e->status === 409 && str_contains($e->problemCode, 'stale_epoch'));
    }

    private function isLeaseLostProblem(ProblemException $e): bool
    {
        return in_array($e->problemCode, self::LEASE_LOST_CODES, true)
            || ($e->status === 409 && str_contains($e->problemCode, 'lease'));
    }

    private static function assertConsoleOnly(): void
    {
        if (! in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            throw new LogicException('PullHostSpiWorker must execute only in a dedicated console worker, never inside PHP-FPM.');
        }
    }
}
