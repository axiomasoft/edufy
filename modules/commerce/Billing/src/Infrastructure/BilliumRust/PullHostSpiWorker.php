<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Infrastructure\Billium\Documents\DeterministicPdf;
use Billing\Infrastructure\Billium\Documents\DocumentRenderBindingStore;
use Billing\Infrastructure\Billium\Documents\EdufyDocumentRenderer;
use Billing\Infrastructure\Billium\Fiscal\AtolFiscalDriver;
use Billing\Infrastructure\Billium\Fiscal\EdufyFiscalPolicySelector;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billing\Infrastructure\Billium\Runtime\CheckoutFinancialCaller;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Money;
use Billium\Core\Contracts\Runner\TransactionContext;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Contracts\LegalDocumentQueries;
use Billium\Documents\Data\DocumentScope;
use Billium\Documents\Data\LegalDocumentView;
use Billium\Documents\Data\RenderDocumentInput;
use Billium\Documents\Data\RenderedArtifact;
use Billium\Documents\Enums\DocumentType;
use Billium\Documents\Enums\LegalDocumentStatus;
use Billium\Execution\Contracts\ExecutionStore;
use Billium\Execution\Contracts\Fiscal\FiscalDriver;
use Billium\Execution\Contracts\MerchantRegistry;
use Billium\Execution\Contracts\WriterAdmission;
use Billium\Execution\Data\AdmissionConflict;
use Billium\Execution\Data\AdmissionPlan;
use Billium\Execution\Data\ArchivedExecutionIdentity;
use Billium\Execution\Data\AttemptRecord;
use Billium\Execution\Data\AuthorizationRecord;
use Billium\Execution\Data\CapabilityDetails;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\CapacitySnapshot;
use Billium\Execution\Data\DispatchDecision;
use Billium\Execution\Data\DispatchRequest;
use Billium\Execution\Data\DispatchTicket;
use Billium\Execution\Data\DriverRequest;
use Billium\Execution\Data\ExecutionLockPlan;
use Billium\Execution\Data\ExecutionReceipt;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\Fiscal\FiscalDriverResult;
use Billium\Execution\Data\Fiscal\FiscalIntentRecord;
use Billium\Execution\Data\Fiscal\FiscalLookupRequest;
use Billium\Execution\Data\Fiscal\FiscalRegisterRequest;
use Billium\Execution\Data\FrozenBinding;
use Billium\Execution\Data\MaterialChange;
use Billium\Execution\Data\MaterialSnapshot;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\NamespaceRecord;
use Billium\Execution\Data\ObservationEmission;
use Billium\Execution\Data\ObservationPartition;
use Billium\Execution\Data\OperationRecord;
use Billium\Execution\Data\ProviderEvidence;
use Billium\Execution\Data\ProviderFact;
use Billium\Execution\Data\ProviderLookupResult;
use Billium\Execution\Data\ProviderWorkClaim;
use Billium\Execution\Data\ProviderWorkInput;
use Billium\Execution\Data\ReconciliationRun;
use Billium\Execution\Data\RecoveryAction;
use Billium\Execution\Data\Reservation;
use Billium\Execution\Data\ResolvedCredentials;
use Billium\Execution\Data\SecretRef;
use Billium\Execution\Data\VerifiedAbsence;
use Billium\Execution\Enums\AttemptState;
use Billium\Execution\Enums\CaptureMode;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Enums\Fiscal\FiscalCallbackTrustStrategy;
use Billium\Execution\Enums\Fiscal\FiscalDriverOutcomeState;
use Billium\Execution\Enums\Fiscal\FiscalIntentState;
use Billium\Execution\Enums\Fiscal\FiscalReceiptKind;
use Billium\Execution\Enums\Fiscal\FiscalRoute;
use Billium\Execution\Enums\NamespaceState;
use Billium\Execution\Enums\ProviderEvidenceMode;
use Billium\Execution\Enums\ProviderLookupState;
use Billium\Execution\Enums\QualificationMode;
use Billium\Execution\Enums\ReservationState;
use Billium\Execution\Enums\WorkState;
use Billium\Execution\Internal\Authority\AuthorityClaims;
use Billium\Execution\Internal\Storage\ExecutionCodec;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Tariffler\Core\Data\Ref as TarifflerRef;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Throwable;

/**
 * Dedicated out-of-FPM pull-mode Host SPI worker (Law I1 / S03 §2).
 *
 * Leases `dispatch_payment`, `render_document`, and `fiscalize` tasks from Billium-Rust
 * via `ExecutionTaskClient::leaseHostTasks()`, enforces authenticated tenant frames (B2),
 * requires durable local admission + WriterAdmission DispatchTicket before real PSP egress (B3),
 * verifies Tariffler JSONB refund freezes (B4), validates provider financial evidence (B5),
 * durably records verified dispatch outcomes BEFORE irreversible `completeHostTask()` (M2),
 * renders Rust-only invoices via DeterministicPdf + Files Vault (M4), runs real ATOL fiscalization
 * with lookup-first recovery credentials (M5), and renews leases conservatively before & between
 * external operations (M6).
 */
final readonly class PullHostSpiWorker
{
    /** @var list<string> */
    public const array DEFAULT_KINDS = ['dispatch_payment', 'render_document', 'fiscalize'];

    private const int FILES_INLINE_LIMIT_BYTES = 15_728_640;

    private const int FILES_MAX_BYTES = 524_288_000;

    private const string YOOKASSA_PAYMENTS_URL = 'https://api.yookassa.ru/v3/payments';

    private const string YOOKASSA_REFUNDS_URL = 'https://api.yookassa.ru/v3/refunds';

    private const string DOCUMENT_TIME_OFFSET = '+03:00';

    /** Conservative minimum remaining lease required before starting a bounded 15s HTTP operation (M6). */
    private const float MIN_OPERATION_LEASE_SECONDS = 20.0;

    /** Safety skew margin subtracted from conservative server-relative lease deadlines (M6). */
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
     * @param  ?Closure(string, array<string, mixed>): array{intent: FiscalIntentRecord, merchantRevision: MerchantRevision, credentials: ResolvedCredentials, route: FiscalRoute}  $fiscalContextResolver
     * @param  ?Closure(): float  $clock
     */
    public function __construct(
        private ExecutionTaskClient $execution,
        private EdufyBilliumRustConfig $config,
        private ?EdufyDispatchEgress $egress = null,
        private ?DocumentRenderer $renderer = null,
        private ?HttpDocumentVaultClient $vault = null,
        private ?FiscalDriver $fiscalDriver = null,
        private ?EdufyMerchantCredentials $credentials = null,
        private ?MerchantRegistry $merchants = null,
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
        private ?WriterAdmission $writer = null,
        private ?TenantRuntime $tenant = null,
        private ?CheckoutFinancialCaller $financialCaller = null,
        private ?DocumentsClient $documents = null,
    ) {}

    /**
     * Build a TenantRuntime Selection matching `EdufyExecutionReadiness::sellerSelection()`.
     */
    public static function sellerSelection(string $sellerRef, string $defaultSellerRef): Selection
    {
        $profile = new ProfileRef('laravel-scoped', 1);
        $hostDefault = function_exists('app') && app()->bound('config')
            ? (string) app('config')->get('edufy-billing-host.default_seller_ref', $defaultSellerRef)
            : $defaultSellerRef;
        if ($sellerRef === $defaultSellerRef || $sellerRef === $hostDefault) {
            return Selection::central($profile);
        }
        if (preg_match('/\Aseller:(school|ministry):(.+)\z/', $sellerRef, $parts) === 1 && trim($parts[2]) !== '') {
            return Selection::tenant(new IsolationIdentity($parts[1], $parts[2]), $profile);
        }

        throw new LogicException("Unrecognized financial seller '{$sellerRef}'.");
    }

    /**
     * Poll one batch of Host SPI tasks for a single seller and execute them outside FPM.
     *
     * @param  ?list<string>  $kinds
     * @return array{
     *   seller_ref: string,
     *   leased: int,
     *   completed: int,
     *   blocked_outgoing: int,
     *   parked_stale_epoch: int,
     *   lease_lost: int,
     *   failed: int,
     *   tasks: list<array<string, mixed>>
     * }
     */
    public function pollOnce(
        string $sellerRef,
        ?array $kinds = null,
        ?int $maxTasks = null,
        ?int $leaseTtlSeconds = null,
        ?int $authorityEpoch = null,
    ): array {
        self::assertConsoleOnly();
        if ($this->egress !== null) {
            EdufyDispatchEgress::assertTx0();
        }

        return $this->runInSellerFrame(
            $sellerRef,
            fn (): array => $this->pollOnceScoped($sellerRef, $kinds, $maxTasks, $leaseTtlSeconds, $authorityEpoch),
        );
    }

    /**
     * M4b.1: Reconcile stranded `rendered` legal-document projections (e.g., after a lost
     * `completeHostTask()` acknowledgement) against Rust's authoritative `listLegalDocuments()` stream.
     *
     * @return array{seller_ref: string, checked: int, promoted: int, still_rendered: int, errors: int}
     */
    public function reconcileRenderedDocuments(string $sellerRef, ?int $authorityEpoch = null, int $limit = 50): array
    {
        self::assertConsoleOnly();
        if ($this->egress !== null) {
            EdufyDispatchEgress::assertTx0();
        }

        return $this->runInSellerFrame(
            $sellerRef,
            function () use ($sellerRef, $authorityEpoch, $limit): array {
                $summary = [
                    'seller_ref' => $sellerRef,
                    'checked' => 0,
                    'promoted' => 0,
                    'still_rendered' => 0,
                    'errors' => 0,
                ];
                $db = $this->dbOrNull();
                if ($db === null || $this->documents === null) {
                    return $summary;
                }
                $table = self::isSqlite($db) ? 'bil_document_projections' : 'commerce.bil_document_projections';
                if (! self::hasProjectionTable($db, $table, 'bil_document_projections')) {
                    return $summary;
                }

                $epoch = $authorityEpoch ?? $this->config->authorityEpochFor($sellerRef);
                $rows = $db->table($table)
                    ->where('seller_ref', $sellerRef)
                    ->where('status', 'rendered')
                    ->orderBy('source_seq', 'asc')
                    ->limit(max(1, $limit))
                    ->get();

                foreach ($rows as $row) {
                    $summary['checked']++;
                    $descriptor = [
                        'accountRef' => (string) ($row->billing_account_ref ?? ''),
                        'documentType' => (string) ($row->document_type ?? ''),
                        'legalDocumentRef' => (string) ($row->legal_document_ref ?? ''),
                        'economicRef' => (string) ($row->economic_ref ?? ''),
                    ];
                    $minSeq = ((int) ($row->source_seq ?? 0)) + 1;
                    $verification = $this->verifyAndPromoteIssuedDocument($sellerRef, $epoch, $descriptor, $minSeq);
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
            },
        );
    }

    /**
     * B2: Ensure every worker operation executes inside an authenticated TenantRuntime frame
     * matching `$sellerRef` AND prepares a Tx0 financial caller via `CheckoutFinancialCaller`
     * so production `MerchantRegistry` / `ExecutionTables` transactions never reacquire
     * financial authority inside Tx1+.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function runInSellerFrame(string $sellerRef, Closure $callback): mixed
    {
        if ($this->financialCaller !== null) {
            return $this->financialCaller->runOrVerifyForSeller($sellerRef, $callback, 'billing:billium-spi-worker');
        }

        if ($this->tenant === null) {
            return $callback();
        }

        $state = $this->tenant->current();
        if ($state->kind === 'active' || $state->kind === 'central') {
            $activeSeller = $this->sellerFromTenantState($state);
            if ($activeSeller !== $sellerRef) {
                throw new DomainException("Active tenant frame '{$activeSeller}' does not match worker seller '{$sellerRef}'.");
            }

            return $callback();
        }

        $selection = self::sellerSelection($sellerRef, $this->config->defaultSellerRef);

        return $this->tenant->run($selection, new Purpose('billing:billium-spi-worker'), static fn () => $callback());
    }

    private function assertActiveTenantMatchesSeller(string $sellerRef): void
    {
        if ($this->tenant === null) {
            return;
        }
        $state = $this->tenant->current();
        $activeSeller = $this->sellerFromTenantState($state);
        if ($activeSeller !== $sellerRef) {
            throw new DomainException("Authenticated tenant scope mismatch: expected '{$sellerRef}', got '{$activeSeller}'.");
        }
    }

    private function sellerFromTenantState(object $state): string
    {
        if ($state->kind === 'central') {
            return $this->config->defaultSellerRef;
        }
        if ($state->kind === 'active') {
            $identity = $state->context->identity ?? null;
            $ns = is_string($identity->namespace ?? null) ? $identity->namespace : '';
            $id = is_string($identity->id ?? null) ? $identity->id : '';

            return 'seller:'.$ns.':'.$id;
        }

        return '<none>';
    }

    /**
     * @param  ?list<string>  $kinds
     * @return array{
     *   seller_ref: string,
     *   leased: int,
     *   completed: int,
     *   blocked_outgoing: int,
     *   parked_stale_epoch: int,
     *   lease_lost: int,
     *   failed: int,
     *   tasks: list<array<string, mixed>>
     * }
     */
    private function pollOnceScoped(
        string $sellerRef,
        ?array $kinds,
        ?int $maxTasks,
        ?int $leaseTtlSeconds,
        ?int $authorityEpoch,
    ): array {
        $effectiveKinds = $kinds ?? $this->config->spiKinds;
        $effectiveMax = $maxTasks ?? $this->config->spiMaxTasks;
        $effectiveTtl = $leaseTtlSeconds ?? $this->config->spiLeaseTtlSeconds;
        $currentEpoch = $authorityEpoch ?? $this->config->authorityEpochFor($sellerRef);

        $stats = [
            'seller_ref' => $sellerRef,
            'leased' => 0,
            'completed' => 0,
            'blocked_outgoing' => 0,
            'parked_stale_epoch' => 0,
            'lease_lost' => 0,
            'failed' => 0,
            'tasks' => [],
        ];

        // M6: Record lease request start timestamp BEFORE network I/O for conservative server-relative deadline.
        $leasedAt = $this->nowSeconds();
        try {
            $leaseResponse = $this->execution->leaseHostTasks(
                $sellerRef,
                $effectiveKinds,
                $effectiveMax,
                $effectiveTtl,
                $currentEpoch,
            );
        } catch (ProblemException $e) {
            if ($this->isStaleEpochProblem($e)) {
                $stats['parked_stale_epoch']++;
                $stats['tasks'][] = [
                    'task_id' => null,
                    'status' => 'parked_stale_epoch',
                    'problem_code' => $e->problemCode,
                ];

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

    /** @return array<string, mixed> */
    public function heartbeat(string $sellerRef, string $taskId, string $leaseToken, ?int $authorityEpoch = null): array
    {
        self::assertConsoleOnly();
        $epoch = $authorityEpoch ?? $this->config->authorityEpochFor($sellerRef);

        return $this->execution->heartbeatHostTask($sellerRef, $taskId, $leaseToken, $epoch);
    }

    /**
     * @param  array<string, mixed>  $task
     * @return array<string, mixed>
     */
    private function processTask(
        string $sellerRef,
        int $currentEpoch,
        array $task,
        float $leasedAt,
        int $leaseTtlSeconds,
    ): array {
        $taskId = (string) ($task['task_id'] ?? '');
        $kind = (string) ($task['kind'] ?? '');
        $leaseToken = (string) ($task['lease_token'] ?? '');
        $taskState = (string) ($task['state'] ?? 'leased');
        $taskEpoch = isset($task['authority_epoch']) ? (int) $task['authority_epoch'] : $currentEpoch;
        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];

        // Guard against stale authority epoch or already-parked task before ANY external side effect.
        if ($taskState === 'parked_stale_epoch' || $taskEpoch < $currentEpoch) {
            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => 'parked_stale_epoch',
                'task_epoch' => $taskEpoch,
                'current_epoch' => $currentEpoch,
            ];
        }

        // M3 & B3: Enforce explicit Rust authority AND fail-closed shadow detection.
        if ($kind === 'dispatch_payment') {
            try {
                $isShadow = $this->isShadowOriginatedTask($sellerRef, $payload);
            } catch (Throwable $e) {
                return [
                    'task_id' => $taskId,
                    'kind' => $kind,
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ];
            }
            if ($isShadow) {
                return [
                    'task_id' => $taskId,
                    'kind' => $kind,
                    'status' => 'blocked_shadow_only',
                    'dispatched' => false,
                ];
            }
            if (! $this->config->canDispatchOutgoingPayments()) {
                return [
                    'task_id' => $taskId,
                    'kind' => $kind,
                    'status' => 'blocked_outgoing_disabled',
                    'dispatched' => false,
                ];
            }
        }

        // M6: Mutable lease state shared with in-flight operation guards.
        $leaseState = [
            'token' => $leaseToken,
            'deadline' => $this->computeTaskDeadline($task, $leasedAt, $leaseTtlSeconds),
            'lost_status' => null,
            'problem_code' => null,
        ];

        $requiredPreFlight = $this->requiredLeaseSecondsForKind($kind, $leaseTtlSeconds);
        $guardLease = function (float $minRequiredSeconds) use (
            $sellerRef,
            $taskId,
            $currentEpoch,
            $leaseTtlSeconds,
            &$leaseState,
        ): void {
            $check = $this->ensureLeaseValid(
                $sellerRef,
                $taskId,
                $leaseState['token'],
                $currentEpoch,
                $leaseState['deadline'],
                $leaseTtlSeconds,
                $minRequiredSeconds,
            );
            $leaseState['token'] = $check['lease_token'];
            $leaseState['deadline'] = $check['deadline'];
            if ($check['status'] !== 'valid') {
                $leaseState['lost_status'] = $check['status'];
                $leaseState['problem_code'] = $check['problem_code'] ?? null;
                throw new RuntimeException('__edufy_spi_lease_abort__:'.$check['status']);
            }
        };

        try {
            // M6: Renew BEFORE starting external work whose bounded duration exceeds remaining lease.
            $guardLease($requiredPreFlight);

            $result = match ($kind) {
                'dispatch_payment' => $this->handleDispatchPayment($sellerRef, $currentEpoch, $task, $guardLease),
                'render_document' => $this->handleRenderDocument($sellerRef, $task, $guardLease),
                'fiscalize' => $this->handleFiscalize($sellerRef, $currentEpoch, $task, $guardLease),
                default => throw new DomainException("Unsupported Billium-Rust Host SPI task kind '{$kind}'."),
            };

            // M2: Durably persist verified dispatch result BEFORE irreversible `completeHostTask()`!
            if ($kind === 'dispatch_payment' && empty($result['_already_persisted'])) {
                $this->persistVerifiedDispatchResult($sellerRef, $payload, $result, 0);
            }
            unset($result['_already_persisted'], $result['_merchant_binding'], $result['_frozen_binding']);

            // Re-verify lease before committing completion in Rust.
            $guardLease(min((float) $this->config->spiLeaseRenewMarginSeconds, max(1.0, $leaseTtlSeconds * 0.5)));
        } catch (RuntimeException $e) {
            if ($leaseState['lost_status'] !== null && str_starts_with($e->getMessage(), '__edufy_spi_lease_abort__:')) {
                return [
                    'task_id' => $taskId,
                    'kind' => $kind,
                    'status' => (string) $leaseState['lost_status'],
                    'problem_code' => $leaseState['problem_code'],
                ];
            }

            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        } catch (DomainException|LogicException $e) {
            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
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
                return [
                    'task_id' => $taskId,
                    'kind' => $kind,
                    'status' => 'parked_stale_epoch',
                    'problem_code' => $e->problemCode,
                ];
            }
            if ($this->isLeaseLostProblem($e)) {
                return [
                    'task_id' => $taskId,
                    'kind' => $kind,
                    'status' => 'lease_lost',
                    'problem_code' => $e->problemCode,
                ];
            }
            throw $e;
        } catch (ConnectionException|RequestException $e) {
            // M4b.1: If a `render_document` completion acknowledgement was lost in flight after Rust
            // committed it, probe Rust's authoritative `listLegalDocuments()` stream immediately so
            // verified issuance is recovered without stranding the document in `rendered`.
            if ($kind === 'render_document' && is_array($result['legalDocument'] ?? null)) {
                $recovered = $this->verifyAndPromoteIssuedDocument(
                    $sellerRef,
                    $currentEpoch,
                    $result['legalDocument'],
                    max(1, ((int) ($task['journal_seq'] ?? 0)) + 1),
                );
                if ($recovered['promoted']) {
                    return [
                        'task_id' => $taskId,
                        'kind' => $kind,
                        'status' => 'completed',
                        'result' => $result,
                        'recovered_from_documents_stream' => true,
                        'issued_seq' => $recovered['issued_seq'],
                    ];
                }
            }

            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => 'failed',
                'error' => 'Host task completion acknowledgement lost: '.$e->getMessage(),
                'completion_uncertain' => true,
            ];
        }

        // M4b.1: NEVER default a missing completion state to `'completed'`!
        $rawCompletionState = $completion['state']
            ?? (is_array($completion['receipt'] ?? null) ? ($completion['receipt']['state'] ?? null) : null);
        $completionState = is_string($rawCompletionState) ? trim($rawCompletionState) : '';
        if ($completionState === 'parked_stale_epoch') {
            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => 'parked_stale_epoch',
            ];
        }
        $completionTaskId = $completion['task_id']
            ?? (is_array($completion['receipt'] ?? null) ? ($completion['receipt']['task_id'] ?? null) : null);
        $completionSeq = BilliumRustPaymentFacade::extractJournalSeq($completion);
        $confirmed = $completionState === 'completed' && $completionTaskId === $taskId;
        if ($kind === 'dispatch_payment') {
            // Rust returns payment_fact(), whose original fact can predate a corroborating completion.
            $fact = $completion['payment_journal_seq'] ?? null;
            $corroborated = $completion['corroborated'] ?? null;
            $confirmed = is_bool($corroborated)
                && is_string($fact) && (string) (int) $fact === $fact && (int) $fact > 0
                && ($corroborated ? (int) $fact < $completionSeq : (int) $fact === $completionSeq)
                && (! array_key_exists('state', $completion) || $completionState === 'completed')
                && (! array_key_exists('task_id', $completion) || $completionTaskId === $taskId);
        }
        if (! $confirmed || ($completion['seller_ref'] ?? null) !== $sellerRef
            || $completionSeq < 1 || ($completion['journal_seq'] ?? null) !== (string) $completionSeq
        ) {
            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => 'failed',
                'error' => 'Host task completion response lacked an affirmative matching completed state.',
                'completion' => $completion,
            ];
        }

        // M2 & M4b.1: Advance monotonic `min_required_seq` after dispatch completion, and promote rendered
        // legal documents to `issued` ONLY AFTER affirmative Rust completion AND authoritative
        // `DocumentsClient::listLegalDocuments()` verification confirms Rust recorded the document!
        if ($kind === 'dispatch_payment') {
            $this->advanceAcquisitionMinSeq($sellerRef, $payload, $completionSeq);
        }
        $documentIssued = null;
        if ($kind === 'render_document' && is_array($result['legalDocument'] ?? null)) {
            $verification = $this->verifyAndPromoteIssuedDocument($sellerRef, $currentEpoch, $result['legalDocument'], $completionSeq);
            $documentIssued = $verification['promoted'];
        }

        $out = [
            'task_id' => $taskId,
            'kind' => $kind,
            'status' => 'completed',
            'result' => $result,
            'completion' => $completion,
        ];
        if ($documentIssued !== null) {
            $out['document_issued'] = $documentIssued;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  Closure(float): void  $guardLease
     * @return array<string, mixed>
     */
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
            throw new DomainException('dispatch_payment task payload requires execution_id matching YooKassa Idempotence-Key constraint (1..64 printable ASCII).');
        }

        $headers = [
            'Idempotence-Key' => $executionId,
            'Idempotency-Key' => $executionId,
        ];

        if ($this->paymentDispatcher !== null) {
            return ($this->paymentDispatcher)($task, $executionId, $headers);
        }

        if ($this->egress === null) {
            throw new LogicException('EdufyDispatchEgress is required to execute dispatch_payment host tasks.');
        }

        EdufyDispatchEgress::assertTx0();
        $this->assertActiveTenantMatchesSeller($sellerRef);

        $provider = (string) ($payload['provider'] ?? $this->config->defaultProvider);
        if ($provider !== 'yookassa') {
            throw new DomainException("Unsupported Billium-Rust dispatch provider '{$provider}'.");
        }

        $operationKind = (string) ($payload['operation_kind'] ?? 'charge');
        if (! in_array($operationKind, ['charge', 'refund'], true)) {
            throw new DomainException("Unsupported dispatch_payment operation_kind '{$operationKind}'.");
        }

        $amountMinor = isset($payload['amount_minor']) && is_numeric($payload['amount_minor'])
            ? (int) $payload['amount_minor']
            : 0;
        $currency = (string) ($payload['currency'] ?? '');
        if ($amountMinor <= 0 || $currency !== 'RUB') {
            throw new DomainException('YooKassa dispatch requires positive amount_minor in RUB.');
        }

        // B3: Require durable, matching local acquisition & execution evidence BEFORE any PSP egress!
        [$localRow, $localReplay] = $this->verifyLocalAdmissionForDispatch(
            $sellerRef,
            $currentEpoch,
            $payload,
            $operationKind,
            $executionId,
            $amountMinor,
            $currency,
            $provider,
        );

        // M2: Resumable completion — if a prior attempt already persisted verified provider evidence
        // locally before crashing ahead of `completeHostTask`, return it without re-charging the PSP.
        $resumed = $this->tryResumePersistedDispatch($localRow, $localReplay, $provider, $operationKind, $executionId, $amountMinor, $currency);
        if ($resumed !== null) {
            return $resumed;
        }

        // Optional extra authorizer hook + MANDATORY WriterAdmission DispatchTicket (B3).
        if ($this->dispatchAuthorizer !== null) {
            ($this->dispatchAuthorizer)($sellerRef, $payload, $operationKind);
        }
        if ($this->writer === null) {
            throw new LogicException('WriterAdmission is required to authorize real PSP dispatch.');
        }

        // Resolve merchant credentials strictly from local host authority (NEVER from task payload!).
        [$auth, $merchantContext] = $this->resolveMerchantAuth($sellerRef, $provider, $operationKind, $payload);
        $amountValue = self::formatMinorAmount($amountMinor);
        $originalProviderPaymentId = null;

        if ($operationKind === 'refund') {
            $refundRef = (string) ($payload['refund_ref'] ?? $payload['operation_ref'] ?? '');
            $originalPaymentRef = (string) ($payload['original_payment_ref'] ?? '');
            if ($refundRef === '' || $originalPaymentRef === '') {
                throw new DomainException('Refund dispatch requires refund_ref and original_payment_ref.');
            }
            $expectedOpRef = $refundRef;

            // B4: Revalidate exact local freeze token, space, canonical Ref JSONB, and amount before dispatch.
            $this->verifyRefundFreezeForDispatch($sellerRef, $payload, $localReplay, $amountMinor);

            // Resolve original YooKassa payment_id locally for the same seller.
            $originalProviderPaymentId = $this->resolveOriginalProviderPaymentId($sellerRef, $originalPaymentRef);
            if ($originalProviderPaymentId === null || trim($originalProviderPaymentId) === '') {
                throw new DomainException("Original YooKassa payment ID unavailable for '{$originalPaymentRef}'.");
            }

            $url = self::YOOKASSA_REFUNDS_URL;
            $body = [
                'amount' => [
                    'value' => $amountValue,
                    'currency' => $currency,
                ],
                'payment_id' => $originalProviderPaymentId,
                'metadata' => [
                    'operation' => $refundRef,
                    'original_operation' => $originalPaymentRef,
                    'execution_id' => $executionId,
                    'seller_ref' => $sellerRef,
                    'kind' => 'refund',
                ],
            ];
            if (is_string($payload['reason'] ?? null) && $payload['reason'] !== '') {
                $body['description'] = $payload['reason'];
            }
        } else {
            $operationRef = (string) ($payload['operation_ref'] ?? $payload['payment_ref'] ?? '');
            if ($operationRef === '') {
                throw new DomainException('Charge dispatch requires non-empty operation_ref.');
            }
            $expectedOpRef = $operationRef;

            $method = match ((string) ($auth['method'] ?? $this->config->defaultPaymentMethod)) {
                'card', 'bank_card' => 'bank_card',
                'sbp' => 'sbp',
                default => throw new DomainException('Unsupported YooKassa payment method.'),
            };
            $returnUrl = (string) ($auth['returnUrl'] ?? $this->config->returnUrl);
            if ($returnUrl === '' || ! filter_var($returnUrl, FILTER_VALIDATE_URL)) {
                throw new DomainException('YooKassa charge dispatch requires a valid return_url.');
            }

            $url = self::YOOKASSA_PAYMENTS_URL;
            $body = [
                'amount' => [
                    'value' => $amountValue,
                    'currency' => $currency,
                ],
                'capture' => true,
                'payment_method_data' => [
                    'type' => $method,
                ],
                'confirmation' => [
                    'type' => 'redirect',
                    'return_url' => $returnUrl,
                ],
                'metadata' => [
                    'operation' => $operationRef,
                    'order_ref' => (string) ($payload['order_ref'] ?? ''),
                    'execution_id' => $executionId,
                    'seller_ref' => $sellerRef,
                    'kind' => 'charge',
                ],
            ];
        }

        // B3: Claim local acquisition via seller-scoped CAS BEFORE WriterAdmission & PSP egress so
        // any competing compensation transition immediately blocks forward payment execution!
        $claimedRow = $this->claimAcquisitionForDispatch(
            $sellerRef,
            $localRow,
            $localReplay,
            $executionId,
            (string) ($task['task_id'] ?? $executionId),
        );

        // B3: Acquire & enforce a signed WriterAdmission DispatchTicket through EdufyDispatchEgress::invoke().
        [$ticket, $driverRequest] = $this->issueDispatchTicket(
            sellerRef: $sellerRef,
            currentEpoch: $currentEpoch,
            task: $task,
            payload: $payload,
            localRow: $claimedRow,
            operationKind: $operationKind,
            operationRef: $expectedOpRef,
            executionId: $executionId,
            amountMinor: $amountMinor,
            currency: $currency,
            merchantContext: $merchantContext,
        );

        // M6: Ensure sufficient lease remains right before the bounded 15s HTTP send.
        $guardLease(self::MIN_OPERATION_LEASE_SECONDS);

        $rawResponse = null;
        $this->egress->invoke($ticket, $driverRequest, function () use ($url, $auth, $body, $headers, &$rawResponse, $claimedRow, $driverRequest): ProviderLookupResult {
            // invoke() has verified the ticket. Commit its attempt before the first possible PSP effect.
            $this->persistAdmittedAttempt($claimedRow, $driverRequest);
            $body['metadata']['binding'] = AuthorityClaims::bindingDigest($driverRequest->binding);
            $body['metadata']['reference'] = $driverRequest->providerReference;
            $rawResponse = $this->egress->request(
                'POST',
                $url,
                [
                    'auth' => [$auth['shopId'], $auth['secretKey']],
                    'json' => (object) $body,
                ],
                $headers,
            )->throw()->json();

            return new ProviderLookupResult(ProviderLookupState::Unavailable, null, null, null, 'rust_spi_egress', null);
        });

        // B5: Strictly verify provider identity, amount, currency, merchant recipient, environment,
        // metadata binding, and refund parent before acknowledging any financial outcome!
        $verified = $this->verifyProviderDispatchResponse(
            response: is_array($rawResponse) ? $rawResponse : [],
            provider: $provider,
            operationKind: $operationKind,
            expectedOpRef: $expectedOpRef,
            executionId: $executionId,
            sellerRef: $sellerRef,
            expectedAmountMinor: $amountMinor,
            expectedAmountValue: $amountValue,
            expectedCurrency: $currency,
            auth: $auth,
            originalProviderPaymentId: $originalProviderPaymentId,
            payload: $payload,
        );
        $verified['_frozen_binding'] = self::frozenBindingFields($driverRequest->binding);
        $verified['_merchant_binding'] = self::merchantBindingFields($driverRequest->binding);

        return $verified;
    }

    /** @return array<string, string> */
    public static function merchantBindingFields(FrozenBinding $binding): array
    {
        return [
            'merchant_revision_ref' => $binding->merchantRevisionRef,
            'merchant_account_ref' => $binding->merchantAccountRef,
            'capability_digest' => $binding->capabilityDigest,
            'driver_id' => $binding->driverId,
            'driver_contract_version' => $binding->driverContractVersion,
        ];
    }

    /** @return array<string, string|null> */
    public static function frozenBindingFields(FrozenBinding $frozenBinding): array
    {
        return [
            'execution_profile' => $frozenBinding->executionProfile,
            'business_intent_ref' => $frozenBinding->businessIntentRef,
            'root_operation_ref' => $frozenBinding->rootOperationRef,
            'merchant_revision_ref' => $frozenBinding->merchantRevisionRef,
            'merchant_account_ref' => $frozenBinding->merchantAccountRef,
            'driver_id' => $frozenBinding->driverId,
            'driver_contract_version' => $frozenBinding->driverContractVersion,
            'capability_digest' => $frozenBinding->capabilityDigest,
            'semantic_digest' => $frozenBinding->semanticDigest,
            'canonicalization_version' => $frozenBinding->canonicalizationVersion,
            'collection_authorization_ref' => $frozenBinding->collectionAuthorizationRef,
            'source_context' => $frozenBinding->sourceContext,
        ];
    }

    /** @param array<string, mixed> $row */
    private function persistAdmittedAttempt(array $row, DriverRequest $request): void
    {
        $db = $this->dbOrNull() ?? throw new LogicException('Missing dispatch storage.');
        $replay = BilliumRustPaymentFacade::decodeReplayPayload($row['replay_payload']);
        $permit = $request->permit;
        $replay['dispatch_claim']['attempt'] = [
            'binding' => ExecutionCodec::value($request->binding),
            'capabilities' => ExecutionCodec::value($request->capabilities),
            'attempt_ref' => $permit->attemptRef,
            'operation_ref' => $permit->operationRef,
            'ticket_ref' => $permit->ticketRef,
            'lease_fence' => $permit->leaseFence,
            'egress_fence_ref' => $permit->egressFenceRef,
            'request_deadline' => $permit->requestDeadlineAt?->format('Y-m-d H:i:s.uP'),
        ];
        $updated = $db->table($this->acquisitionsTable($db))
            ->where('acquisition_id', $row['acquisition_id'])
            ->where('seller_ref', $row['seller_ref'])
            ->where('state', 'dispatched')
            ->where('version', $permit->leaseFence)
            ->where('execution_id', $request->providerReference)
            ->update([
                'version' => $permit->leaseFence + 1,
                'replay_payload' => json_encode($replay, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'updated_at' => (new DateTimeImmutable)->format('Y-m-d H:i:s.uP'),
            ]);
        if ($updated !== 1 || $permit->requestDeadlineAt <= new DateTimeImmutable) {
            throw new DomainException('Dispatch claim superseded or expired before PSP egress.');
        }
    }

    /**
     * B5: Validate provider response against immutable local evidence. Any mismatch records an
     * unresolved discrepancy and throws DomainException to prohibit false financial confirmation.
     *
     * @param  array<string, mixed>  $response
     * @param  array{shopId: string, secretKey: string, returnUrl?: string, method?: string}  $auth
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function verifyProviderDispatchResponse(
        array $response,
        string $provider,
        string $operationKind,
        string $expectedOpRef,
        string $executionId,
        string $sellerRef,
        int $expectedAmountMinor,
        string $expectedAmountValue,
        string $expectedCurrency,
        array $auth,
        ?string $originalProviderPaymentId,
        array $payload,
    ): array {
        $providerId = $response['id'] ?? null;
        if (! is_string($providerId) || trim($providerId) === '') {
            $this->recordDiscrepancy($sellerRef, $expectedOpRef, $payload, 'missing_provider_id');
            throw new DomainException('Provider returned an invalid payment/refund response without id.');
        }

        $rawStatus = $response['status'] ?? null;
        if (! is_string($rawStatus) || ! in_array($rawStatus, ['pending', 'waiting_for_capture', 'succeeded', 'canceled'], true)) {
            $this->recordDiscrepancy($sellerRef, $expectedOpRef, $payload, 'unrecognized_provider_status');
            throw new DomainException('Provider returned an unrecognized status.');
        }

        $amount = $response['amount'] ?? null;
        if (! is_array($amount)
            || ($amount['value'] ?? null) !== $expectedAmountValue
            || ($amount['currency'] ?? null) !== $expectedCurrency
        ) {
            $this->recordDiscrepancy($sellerRef, $expectedOpRef, $payload, 'amount_or_currency_mismatch');
            throw new DomainException(sprintf(
                'Provider response amount/currency mismatch: expected %s %s, got %s %s.',
                $expectedAmountValue,
                $expectedCurrency,
                is_array($amount) ? (string) ($amount['value'] ?? '<missing>') : '<missing>',
                is_array($amount) ? (string) ($amount['currency'] ?? '<missing>') : '<missing>',
            ));
        }

        $meta = $response['metadata'] ?? null;
        if (! is_array($meta)
            || ($meta['operation'] ?? null) !== $expectedOpRef
            || ($meta['execution_id'] ?? null) !== $executionId
            || ($meta['seller_ref'] ?? null) !== $sellerRef
            || ($meta['kind'] ?? null) !== $operationKind
        ) {
            $this->recordDiscrepancy($sellerRef, $expectedOpRef, $payload, 'provider_metadata_mismatch');
            throw new DomainException('Provider response metadata does not match immutable local operation binding.');
        }

        $expectedTestEnv = $this->vaultEnvironment() === 'test';
        if ($operationKind === 'charge') {
            $recipientAccount = $response['recipient']['account_id'] ?? null;
            if (! is_string($recipientAccount) || $recipientAccount !== $auth['shopId']) {
                $this->recordDiscrepancy($sellerRef, $expectedOpRef, $payload, 'provider_recipient_mismatch');
                throw new DomainException('Provider response recipient.account_id does not match authenticated shopId.');
            }
            if (! is_bool($response['test'] ?? null) || $response['test'] !== $expectedTestEnv) {
                $this->recordDiscrepancy($sellerRef, $expectedOpRef, $payload, 'provider_environment_mismatch');
                throw new DomainException('Provider response environment flag does not match host environment.');
            }
        } else {
            if (($response['payment_id'] ?? null) !== $originalProviderPaymentId) {
                $this->recordDiscrepancy($sellerRef, $expectedOpRef, $payload, 'provider_refund_parent_mismatch');
                throw new DomainException('Provider refund response payment_id does not match original payment.');
            }
            if (array_key_exists('recipient', $response) && (($response['recipient']['account_id'] ?? null) !== $auth['shopId'])) {
                $this->recordDiscrepancy($sellerRef, $expectedOpRef, $payload, 'provider_recipient_mismatch');
                throw new DomainException('Provider refund response recipient.account_id does not match authenticated shopId.');
            }
            if (array_key_exists('test', $response) && (! is_bool($response['test']) || $response['test'] !== $expectedTestEnv)) {
                $this->recordDiscrepancy($sellerRef, $expectedOpRef, $payload, 'provider_environment_mismatch');
                throw new DomainException('Provider refund response environment flag does not match host environment.');
            }
        }

        $normalizedStatus = match ($rawStatus) {
            'succeeded' => 'succeeded',
            'canceled' => 'canceled',
            default => 'pending',
        };

        $confirmationUrl = $operationKind === 'charge'
            && is_string($response['confirmation']['confirmation_url'] ?? null)
            && $response['confirmation']['confirmation_url'] !== ''
            ? $response['confirmation']['confirmation_url']
            : null;

        $evidenceDigest = 'sha256:'.hash('sha256', json_encode([
            'provider' => $provider,
            'id' => $providerId,
            'operation_kind' => $operationKind,
            'operation' => $expectedOpRef,
            'execution_id' => $executionId,
            'seller_ref' => $sellerRef,
            'status' => $rawStatus,
            'amount' => $amount,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return [
            ...self::paymentFact($normalizedStatus, $operationKind, $expectedAmountMinor, $expectedCurrency),
            'provider' => $provider,
            'execution_id' => $executionId,
            'external_payment_ref' => $providerId,
            'provider_evidence_digest' => $evidenceDigest,
            'confirmation_url' => $confirmationUrl,
        ];
    }

    /** @return array<string, mixed> */
    private static function paymentFact(string $status, string $operationKind, int $amountMinor, string $currency): array
    {
        return [
            'operation_kind' => $operationKind,
            'provider_status' => $status,
            'verified_amount_minor' => $amountMinor,
            'verified_currency' => $currency,
            'outcome' => match ($status) {
                'succeeded' => 'confirmed',
                'canceled' => 'declined',
                default => 'pending',
            },
            'action' => $operationKind === 'refund' ? 'refund' : 'execute',
            'money' => ['minor' => (string) $amountMinor, 'currency' => $currency],
        ];
    }

    /**
     * M4 & M6: Render Rust-only invoice PDF via Rust-compatible DeterministicPdf (or injected DocumentRenderer),
     * upload to Files Vault (`HttpDocumentVaultClient`) with lease checks before and between requests,
     * validate the immutable confirmation, and record local projection.
     *
     * @param  array<string, mixed>  $task
     * @param  Closure(float): void  $guardLease
     * @return array<string, mixed>
     */
    private function handleRenderDocument(string $sellerRef, array $task, Closure $guardLease): array
    {
        if ($this->documentRenderer !== null) {
            return ($this->documentRenderer)($task);
        }

        if ($this->vault === null) {
            throw new LogicException('HttpDocumentVaultClient is required for render_document host tasks.');
        }

        $this->assertActiveTenantMatchesSeller($sellerRef);
        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        [$renderInput, $meta] = $this->buildRenderDocumentInput($sellerRef, $task, $payload);

        // M6: Guard lease before CPU-bound PDF generation.
        $guardLease(self::MIN_OPERATION_LEASE_SECONDS);

        $artifact = $this->renderDocumentArtifact($renderInput, $meta['issued_at']);
        $bytes = $artifact->bytes;
        $size = strlen($bytes);
        $expectedHexSha256 = hash('sha256', $bytes);
        $expectedPrefixedDigest = 'sha256:'.$expectedHexSha256;

        if ($artifact->contentType !== 'application/pdf'
            || $size < 1
            || $size > self::FILES_MAX_BYTES
            || ! str_starts_with($bytes, '%PDF-')
            || ! hash_equals($expectedPrefixedDigest, $artifact->outputDigest)
        ) {
            throw new DomainException('Renderer produced an invalid or mismatched PDF artifact.');
        }

        $vaultEnv = $this->vaultEnvironment();
        $credential = $this->filesActorCredential();
        [$scopeType, $scopeId] = self::resolveVaultScope($sellerRef, $renderInput->termsSnapshot);
        $ownerRef = self::normalizeFilesOwnerRef($meta['billing_account_ref'], $scopeType, $scopeId);
        $reportingYear = $meta['reporting_year'];
        $category = $meta['document_category'];
        $filename = self::sanitizeFilename($renderInput->legalNumber.'-'.substr($expectedHexSha256, 0, 16).'.pdf');
        $correlationId = CallContext::uuid();
        $holdUntil = (new DateTimeImmutable(sprintf('%d-12-31T23:59:59.000000Z', $reportingYear + 5), new DateTimeZone('UTC')))
            ->format('Y-m-d\TH:i:s.u\Z');

        $storePayload = [
            'drive_profile' => 'billing-legal-docs',
            'folder_path' => '/'.$vaultEnv.'/'.$reportingYear.'/'.$category,
            'filename' => $filename,
            'content_type' => 'application/pdf',
            'document_category' => $category,
            'reporting_year' => $reportingYear,
            'legal_hold' => [
                'reason' => 'statutory_accounting_402fz',
                'requested_until' => $holdUntil,
            ],
            'properties' => [
                'seller_ref' => $sellerRef,
                'environment' => $vaultEnv,
                'owner_ref' => $ownerRef,
                'billing_account_ref' => $meta['billing_account_ref'],
                'legal_document_ref' => $renderInput->legalDocumentRef,
                'document_number' => $renderInput->legalNumber,
                'reporting_year' => (string) $reportingYear,
                'task_id' => (string) ($task['task_id'] ?? ''),
            ],
            'expected_sha256' => $expectedHexSha256,
        ];

        $forceStaged = ($payload['force_staged_upload'] ?? false) === true;
        if ($size <= self::FILES_INLINE_LIMIT_BYTES && ! $forceStaged) {
            $storePayload['content_base64'] = base64_encode($bytes);
        } else {
            // M6: Verify/renew lease BEFORE starting staged upload sequence.
            $guardLease(self::MIN_OPERATION_LEASE_SECONDS);
            $initContext = new CallContext(
                Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy:files:init:'.$sellerRef.':'.$renderInput->legalDocumentRef.':'.$expectedHexSha256)->toString(),
                $correlationId,
                [
                    'type' => $scopeType,
                    'owner' => 'files',
                    'id' => $scopeId,
                    'purpose' => 'documents.uploads.init.'.$vaultEnv,
                ],
                $credential,
            );
            $stagedId = $this->vault->upload([
                'drive_profile' => 'billing-legal-docs',
                'owner_ref' => $ownerRef,
                'filename' => $filename,
                'content_type' => 'application/pdf',
                'total_size_bytes' => $size,
                'expected_sha256' => $expectedHexSha256,
            ], $bytes, $initContext, static fn () => $guardLease(self::MIN_OPERATION_LEASE_SECONDS));
            $storePayload['staged_upload_id'] = $stagedId;
        }

        // M6: Verify/renew lease AFTER staged upload (or PDF render) and BEFORE immutable store!
        $guardLease(self::MIN_OPERATION_LEASE_SECONDS);

        $storeContext = new CallContext(
            Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy:files:store:'.$sellerRef.':'.$renderInput->legalDocumentRef.':'.$expectedHexSha256)->toString(),
            $correlationId,
            [
                'type' => $scopeType,
                'owner' => 'files',
                'id' => $scopeId,
                'purpose' => 'documents.store_immutable.'.$vaultEnv,
            ],
            $credential,
        );

        $wireResult = $this->vault->call('files.documents.store_immutable', $storePayload, $storeContext);
        $stored = HttpDocumentVaultClient::result($wireResult);

        $nodeId = $stored['node_id'] ?? null;
        $revisionId = $stored['revision_id'] ?? null;
        $blobRef = $stored['blob_ref'] ?? null;
        $storedSha = $stored['sha256'] ?? null;
        $storedSize = $stored['size_bytes'] ?? null;
        if (! is_string($nodeId) || ! Str::isUuid($nodeId)
            || ! is_string($revisionId) || ! Str::isUuid($revisionId)
            || ! is_string($blobRef) || $blobRef === ''
            || $storedSha !== $expectedHexSha256
            || (int) $storedSize !== $size
        ) {
            throw new DomainException('Files did not return a verified immutable document storage confirmation.');
        }

        $vaulterFileRef = 'vaulter:'.$nodeId.':'.$revisionId.':'.$blobRef;
        $rendererLabel = $this->renderer !== null
            ? $this->renderer->rendererName().'@'.$this->renderer->rendererVersion()
            : EdufyDocumentRenderer::NAME.'@'.EdufyDocumentRenderer::VERSION;

        $this->persistDocumentProjection(
            sellerRef: $sellerRef,
            legalDocumentRef: $renderInput->legalDocumentRef,
            billingAccountRef: $meta['billing_account_ref'],
            economicRef: $meta['invoice_ref'],
            documentType: $category,
            currency: $renderInput->currency,
            totalMinor: $renderInput->totalMinor,
            vaulterFileRef: $vaulterFileRef,
            pdfSha256: $expectedPrefixedDigest,
            sourceSeq: max(1, (int) ($task['journal_seq'] ?? 1)),
        );

        return [
            'vaulter_file_ref' => $vaulterFileRef,
            'pdf_sha256' => $expectedPrefixedDigest,
            'size_bytes' => $size,
            'renderer' => $rendererLabel,
            'legalDocument' => [
                'accountRef' => $meta['billing_account_ref'],
                'documentType' => $category,
                'legalDocumentRef' => $renderInput->legalDocumentRef,
                'economicRef' => $meta['invoice_ref'],
            ],
        ];
    }

    /**
     * M4: Render a deterministic PDF artifact for Rust-only invoices without requiring legacy
     * `billium_document_legal` or `billium_document_render_request` rows.
     * Uses `EdufyDocumentRenderer` when legacy bindings exist, or `DeterministicPdf` directly
     * (byte-identical PDF engine, Moscow +03:00 date, DejaVuSans font, ST00012 QR code).
     */
    private function renderDocumentArtifact(RenderDocumentInput $input, DateTimeImmutable $issuedAt): RenderedArtifact
    {
        if ($this->renderer !== null && ! ($this->renderer instanceof EdufyDocumentRenderer)) {
            return $this->renderer->render($input);
        }

        if ($this->renderer instanceof EdufyDocumentRenderer) {
            try {
                return $this->renderer->render($input);
            } catch (DomainException $e) {
                $msg = $e->getMessage();
                if (! str_contains($msg, 'Frozen legal document was not found')
                    && ! str_contains($msg, 'No matching Billium render request')
                ) {
                    throw $e;
                }
                // Rust-only invoice: legacy billium_document_legal / render_request do not exist.
                // Fall through to Rust-compatible DeterministicPdf rendering below.
            }
        }

        return self::renderRustDeterministicPdf($input, $issuedAt);
    }

    /**
     * Deterministic PDF generation matching `EdufyDocumentRenderer` using `DeterministicPdf` + `QRCode`,
     * requiring Tx0 and operating purely on authenticated Rust invoice snapshots (M4).
     */
    public static function renderRustDeterministicPdf(RenderDocumentInput $input, DateTimeImmutable $issuedAt): RenderedArtifact
    {
        if (function_exists('app') && app()->bound('db')) {
            DocumentRenderBindingStore::assertOutsideTransaction();
        }

        $title = match ($input->documentType) {
            DocumentType::Invoice => 'Счёт на оплату',
            DocumentType::Act => 'Акт оказанных услуг',
            DocumentType::UniversalTransfer => 'Универсальный передаточный документ',
            DocumentType::CreditNote => 'Кредит-нота',
            DocumentType::Correction => 'Корректировочный документ',
        };
        $pdf = new DeterministicPdf;
        $heading = $title.' № '.$input->legalNumber;
        $pdf->paragraph($heading, 17);
        $pdf->paragraph($issuedAt->setTimezone(new DateTimeZone(self::DOCUMENT_TIME_OFFSET))->format('d.m.Y'));
        $pdf->space();
        $pdf->row([[261, 'Продавец'], [262, 'Покупатель']]);
        $pdf->row([
            [261, self::formatPartySnapshot($input->sellerSnapshot)],
            [262, self::formatPartySnapshot($input->buyerSnapshot)],
        ]);
        $pdf->space();
        foreach (['kbk' => 'КБК', 'ikz' => 'ИКЗ', 'contractNumber' => 'Договор'] as $key => $caption) {
            if (is_string($input->termsSnapshot[$key] ?? null)) {
                $pdf->paragraph($caption.' '.$input->termsSnapshot[$key]);
            }
        }
        $taxLines = array_column($input->taxSnapshot['lines'] ?? [], null, 'lineRef');
        $pdf->row([[220, 'Товар или услуга'], [80, 'Количество'], [83, 'Код НДС'], [140, 'Сумма, '.$input->currency]]);
        foreach ($input->linesSnapshot as $line) {
            $tax = $taxLines[$line['lineRef'] ?? ''] ?? [];
            $pdf->row([
                [220, (string) (($line['description'] ?? '') ?: ($line['componentRef'] ?? ''))],
                [80, (string) ($line['quantity'] ?? '')],
                [83, (string) ($tax['taxCode'] ?? $line['taxCode'] ?? '')],
                [140, self::formatRussianMoney((int) ($tax['grossMinor'] ?? $line['grossMinor'] ?? $line['netMinor'] ?? 0))],
            ]);
        }
        $pdf->space();
        $pdf->paragraph('Без налога '.self::formatRussianMoney($input->subtotalMinor).' '.$input->currency);
        $pdf->paragraph('НДС '.self::formatRussianMoney($input->taxMinor).' '.$input->currency);
        $pdf->paragraph('Итого '.self::formatRussianMoney($input->totalMinor).' '.$input->currency, 12);
        if (isset($input->taxSnapshot['noTaxReason'])) {
            $pdf->paragraph((string) $input->taxSnapshot['noTaxReason']);
        }
        if (isset($input->taxSnapshot['taxPolicyVersion'])) {
            $pdf->paragraph('Налоговая политика '.$input->taxSnapshot['taxPolicyVersion']);
        }
        if ($input->documentType === DocumentType::Invoice && ($qr = self::buildPaymentQr($input)) !== null) {
            $pdf->space();
            $pdf->qr($qr);
        }

        $documentId = substr(hash('sha256', $input->legalDocumentRef), 0, 32);
        $bytes = $pdf->bytes($heading, $issuedAt, $documentId);
        $digest = 'sha256:'.hash('sha256', $bytes);

        return new RenderedArtifact('application/pdf', $bytes, $digest);
    }

    /**
     * M5 & M6: Invoke real `FiscalDriver::registerReceipt()` (or `findReceipt()` for recovery)
     * with lookup-first credentials and durable Rust execution/document evidence.
     *
     * @param  array<string, mixed>  $task
     * @param  Closure(float): void  $guardLease
     * @return array<string, mixed>
     */
    private function handleFiscalize(string $sellerRef, int $currentEpoch, array $task, Closure $guardLease): array
    {
        if ($this->fiscalizer !== null) {
            return ($this->fiscalizer)($task);
        }

        if ($this->fiscalDriver === null) {
            throw new LogicException('FiscalDriver (AtolFiscalDriver) is required for fiscalize host tasks.');
        }

        if ($this->egress !== null) {
            EdufyDispatchEgress::assertTx0();
        }
        $this->assertActiveTenantMatchesSeller($sellerRef);

        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];

        $ctx = $this->resolveFiscalContext($sellerRef, $task, $payload);
        $intent = $ctx['intent'];
        // Reconcile only after binding the task to the local payment (the original sale for refunds).
        $this->reconcileRenderedDocumentForFiscal($sellerRef, $currentEpoch, $payload, $intent, $guardLease);
        $merchantRevision = $ctx['merchantRevision'];
        $credentials = $ctx['credentials'];
        $route = $ctx['route'];
        $externalId = $intent->externalId;
        $providerReceiptId = is_string($payload['provider_receipt_id'] ?? null) && $payload['provider_receipt_id'] !== ''
            ? $payload['provider_receipt_id']
            : $intent->providerReceiptId;

        // M5: Ensure sufficient lease remains BEFORE AND BETWEEN multi-request ATOL calls (getToken + sell/report).
        $guardLease(self::MIN_OPERATION_LEASE_SECONDS);

        $invokeFiscal = function () use ($providerReceiptId, $intent, $merchantRevision, $credentials, $externalId, $route): FiscalDriverResult {
            return $providerReceiptId !== null
                ? $this->fiscalDriver->findReceipt(new FiscalLookupRequest(
                    intent: $intent,
                    merchantRevision: $merchantRevision,
                    credentials: $credentials,
                    externalId: $externalId,
                    providerReceiptId: $providerReceiptId,
                    route: $route,
                ))
                : $this->fiscalDriver->registerReceipt(new FiscalRegisterRequest(
                    intent: $intent,
                    merchantRevision: $merchantRevision,
                    credentials: $credentials,
                    externalId: $externalId,
                    route: $route,
                    amount: $intent->amount,
                    payloadSnapshot: $intent->payloadSnapshot,
                ));
        };

        $outcome = $this->egress !== null
            ? $this->egress->withBeforeRequestHook(
                static fn () => $guardLease(self::MIN_OPERATION_LEASE_SECONDS),
                $invokeFiscal,
            )
            : $invokeFiscal();

        return $this->validateFiscalOutcome($outcome, $externalId);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateFiscalOutcome(FiscalDriverResult $outcome, string $externalId): array
    {
        $driver = $this->fiscalDriver ?? throw new LogicException('FiscalDriver missing.');
        $receiptId = $outcome->providerReceiptId;

        if ($outcome->state === FiscalDriverOutcomeState::Registered) {
            if (! is_string($receiptId) || trim($receiptId) === ''
                || ! is_string($outcome->fiscalDocumentNumber) || trim($outcome->fiscalDocumentNumber) === ''
            ) {
                throw new DomainException('Fiscal driver returned Registered without providerReceiptId and fiscalDocumentNumber.');
            }

            return [
                'driver_id' => $driver->driverId(),
                'contract_version' => $driver->contractVersion(),
                'external_id' => $externalId,
                'provider_receipt_id' => $receiptId,
                'fiscal_document_number' => $outcome->fiscalDocumentNumber,
                'status' => 'registered',
            ];
        }

        if ($outcome->state === FiscalDriverOutcomeState::Submitted) {
            if (! is_string($receiptId) || trim($receiptId) === '') {
                throw new DomainException('Fiscal driver returned Submitted without providerReceiptId.');
            }

            return [
                'driver_id' => $driver->driverId(),
                'contract_version' => $driver->contractVersion(),
                'external_id' => $externalId,
                'provider_receipt_id' => $receiptId,
                'fiscal_document_number' => $outcome->fiscalDocumentNumber,
                'status' => 'submitted',
            ];
        }

        throw new DomainException(sprintf(
            'Fiscal receipt submission not durably confirmed (state=%s).',
            $outcome->state->value,
        ));
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $payload
     * @return array{0: RenderDocumentInput, 1: array{billing_account_ref: string, invoice_ref: string, reporting_year: int, document_category: string, issued_at: DateTimeImmutable}}
     */
    private function buildRenderDocumentInput(string $sellerRef, array $task, array $payload): array
    {
        $receipt = is_array($payload['receipt'] ?? null) ? $payload['receipt'] : [];
        $invoice = is_array($payload['invoice'] ?? null) ? $payload['invoice'] : [];
        $obligation = is_array($payload['obligation'] ?? null) ? $payload['obligation'] : [];
        $snapshot = is_array($invoice['snapshot'] ?? null) ? $invoice['snapshot'] : [];

        $invoiceRef = (string) ($receipt['invoiceRef'] ?? $invoice['invoiceRef'] ?? $payload['invoice_ref'] ?? '');
        $legalNumber = (string) ($receipt['invoiceNo'] ?? $payload['legal_number'] ?? '');
        $billingAccountRef = (string) ($invoice['billingAccountRef'] ?? $obligation['billingAccountRef'] ?? $snapshot['billingAccountRef'] ?? '');

        // M4: Enrich and cross-check against durable local acquisition snapshot when DB is available.
        $localReplay = $this->loadLocalReplayByInvoice($sellerRef, $invoiceRef);
        if ($localReplay !== []) {
            if ($billingAccountRef !== '' && isset($localReplay['billing_account_ref'])
                && $localReplay['billing_account_ref'] !== $billingAccountRef
            ) {
                throw new DomainException('render_document billingAccountRef does not match local acquisition.');
            }
            $billingAccountRef = $billingAccountRef !== '' ? $billingAccountRef : (string) ($localReplay['billing_account_ref'] ?? '');
        }

        $legalDocumentRef = (string) ($payload['legal_document_ref']
            ?? $receipt['legalDocumentRef']
            ?? $snapshot['legalDocumentRef']
            ?? $localReplay['legal_document_ref']
            ?? ($invoiceRef !== '' ? 'legal:'.$invoiceRef : ''));

        if ($invoiceRef === '' || $legalDocumentRef === '' || $legalNumber === '' || $billingAccountRef === '') {
            throw new DomainException('render_document task payload is missing required receipt/invoice/obligation fields.');
        }

        $currency = (string) ($obligation['money']['currency'] ?? $payload['currency'] ?? $localReplay['currency'] ?? 'RUB');
        $totalMinor = isset($obligation['money']['minor']) && is_numeric($obligation['money']['minor'])
            ? (int) $obligation['money']['minor']
            : 0;
        if ($totalMinor <= 0) {
            throw new DomainException('render_document task requires positive obligation.money.minor.');
        }
        if ($localReplay !== [] && isset($localReplay['amount_minor']) && (int) $localReplay['amount_minor'] !== $totalMinor) {
            throw new DomainException('render_document totalMinor does not match local acquisition.');
        }

        $invoiceLines = is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [];
        $taxMinor = 0;
        foreach ($invoiceLines as $line) {
            if (is_array($line) && isset($line['taxMinor']) && is_numeric($line['taxMinor'])) {
                $taxMinor += (int) $line['taxMinor'];
            }
        }
        $subtotalMinor = max(0, $totalMinor - $taxMinor);

        $rawOrderLines = is_array($snapshot['lines'] ?? null)
            ? $snapshot['lines']
            : (is_array($localReplay['lines'] ?? null) ? $localReplay['lines'] : []);
        $linesSnapshot = [];
        foreach ($rawOrderLines as $idx => $line) {
            if (! is_array($line)) {
                continue;
            }
            $lineTotal = (int) ($line['total'] ?? $totalMinor);
            $lineTax = (int) ($line['tax'] ?? 0);
            $linesSnapshot[] = [
                'lineRef' => (string) ($line['id'] ?? ('line-'.($idx + 1))),
                'componentRef' => (string) ($line['component'] ?? ($obligation['componentRef'] ?? 'checkout')),
                'description' => (string) ($line['name'] ?? ($line['component'] ?? 'Service')),
                'quantity' => (string) ($line['quantity'] ?? 1),
                'netMinor' => max(0, $lineTotal - $lineTax),
                'taxMinor' => $lineTax,
                'grossMinor' => $lineTotal,
            ];
        }
        if ($linesSnapshot === []) {
            $linesSnapshot[] = [
                'lineRef' => (string) ($obligation['obligationRef'] ?? 'line-1'),
                'componentRef' => (string) ($obligation['componentRef'] ?? 'checkout'),
                'description' => (string) ($obligation['componentRef'] ?? 'Service'),
                'quantity' => '1',
                'netMinor' => $subtotalMinor,
                'taxMinor' => $taxMinor,
                'grossMinor' => $totalMinor,
            ];
        }

        $category = (string) ($payload['document_type'] ?? $snapshot['documentType'] ?? $localReplay['document_type'] ?? 'invoice');
        $documentType = DocumentType::tryFrom($category) ?? DocumentType::Invoice;
        $rawPlacedAt = $snapshot['placedAt'] ?? $localReplay['placed_at'] ?? null;
        $issuedAt = is_string($rawPlacedAt) && $rawPlacedAt !== ''
            ? new DateTimeImmutable($rawPlacedAt, new DateTimeZone('UTC'))
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $reportingYear = (int) $issuedAt->format('Y');

        $sellerSnapshot = is_array($snapshot['sellerSnapshot'] ?? null) && $snapshot['sellerSnapshot'] !== []
            ? $snapshot['sellerSnapshot']
            : (is_array($localReplay['seller_snapshot'] ?? null) ? $localReplay['seller_snapshot'] : []);
        $buyerSnapshot = is_array($snapshot['buyerSnapshot'] ?? null) && $snapshot['buyerSnapshot'] !== []
            ? $snapshot['buyerSnapshot']
            : (is_array($localReplay['buyer_snapshot'] ?? null) ? $localReplay['buyer_snapshot'] : []);
        $taxSnapshot = is_array($snapshot['taxSnapshot'] ?? null) && $snapshot['taxSnapshot'] !== []
            ? $snapshot['taxSnapshot']
            : (is_array($localReplay['tax_snapshot'] ?? null) ? $localReplay['tax_snapshot'] : []);
        $termsSnapshot = is_array($snapshot['termsSnapshot'] ?? null) && $snapshot['termsSnapshot'] !== []
            ? $snapshot['termsSnapshot']
            : (is_array($localReplay['terms_snapshot'] ?? null) && $localReplay['terms_snapshot'] !== []
                ? $localReplay['terms_snapshot']
                : [
                    'billingAccountRef' => $billingAccountRef,
                    'reportingPeriodEnd' => $issuedAt->format('Y-m-d'),
                ]);

        $approvedDigest = (string) ($payload['approved_snapshot_digest']
            ?? $snapshot['approvedSnapshotDigest']
            ?? $localReplay['approved_snapshot_digest']
            ?? '');
        if ($approvedDigest === '') {
            $approvedDigest = 'sha256:'.hash('sha256', json_encode([
                'sellerRef' => $sellerRef,
                'legalDocumentRef' => $legalDocumentRef,
                'invoiceRef' => $invoiceRef,
                'billingAccountRef' => $billingAccountRef,
                'currency' => $currency,
                'totalMinor' => $totalMinor,
                'taxMinor' => $taxMinor,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }

        $renderInput = new RenderDocumentInput(
            sellerRef: $sellerRef,
            environment: $this->vaultEnvironment(),
            legalDocumentRef: $legalDocumentRef,
            documentRevision: (int) ($payload['document_revision'] ?? 1),
            legalNumber: $legalNumber,
            documentType: $documentType,
            approvedSnapshotDigest: $approvedDigest,
            templateId: (string) ($payload['template_id'] ?? 'ru-primary'),
            templateVersion: (string) ($payload['template_version'] ?? '1'),
            templateDigest: (string) ($payload['template_digest'] ?? 'ru-primary-v1'),
            locale: (string) ($payload['locale'] ?? 'ru'),
            currency: $currency,
            subtotalMinor: $subtotalMinor,
            taxMinor: $taxMinor,
            totalMinor: $totalMinor,
            sellerSnapshot: $sellerSnapshot,
            buyerSnapshot: $buyerSnapshot,
            taxSnapshot: $taxSnapshot,
            termsSnapshot: $termsSnapshot,
            linesSnapshot: $linesSnapshot,
            displayMetadata: is_array($snapshot['displayMetadata'] ?? null) ? $snapshot['displayMetadata'] : [],
        );

        return [
            $renderInput,
            [
                'billing_account_ref' => $billingAccountRef,
                'invoice_ref' => $invoiceRef,
                'reporting_year' => $reportingYear,
                'document_category' => $documentType->value,
                'issued_at' => $issuedAt,
            ],
        ];
    }

    /**
     * An observation can have a different causation_ref from the original dispatch.
     * In that case the PSP reference must identify exactly one local acquisition.
     *
     * @param  array<string, mixed>  $payload
     * @return array{string, string}
     */
    private function fiscalPaymentRefs(
        string $sellerRef,
        ?string $cause,
        array $payload,
        FiscalReceiptKind $kind,
        int $amountMinor,
        string $currency,
    ): array {
        $externalRef = $payload['external_payment_ref'] ?? null;
        $provider = $payload['provider'] ?? null;
        if (! is_string($externalRef) || trim($externalRef) === '' || ! is_string($provider) || trim($provider) === '') {
            throw new DomainException('Fiscal task requires a provider and external payment reference.');
        }

        $db = $this->dbOrNull() ?? throw new DomainException('Missing fiscal acquisition store.');
        $matches = $db->table($this->acquisitionsTable($db))
            ->where('seller_ref', $sellerRef)
            ->where('shadow_only', false)
            ->where('external_payment_ref', $externalRef)
            ->orderByRaw('CASE WHEN CAST(acquisition_id AS TEXT) = ? THEN 0 ELSE 1 END', [$cause])
            ->limit(2)
            ->get();
        $row = $matches->first();
        if ($row === null || ($matches->count() > 1 && $row->acquisition_id !== $cause)) {
            throw new DomainException('Unknown or ambiguous fiscal payment reference.');
        }

        $replay = BilliumRustPaymentFacade::decodeReplayPayload($row->replay_payload);
        $expectedKind = match ($kind) {
            FiscalReceiptKind::Sale => BilliumRustPaymentFacade::KIND_ACQUIRING,
            FiscalReceiptKind::Refund => BilliumRustPaymentFacade::KIND_REFUND,
            default => throw new DomainException('Unsupported Rust fiscal receipt kind.'),
        };
        if ($row->acquisition_kind !== $expectedKind
            || ($replay['provider'] ?? null) !== $provider
            || ($replay['amount_minor'] ?? null) !== $amountMinor
            || ($replay['currency'] ?? null) !== $currency
            || ($replay['shadow_only'] ?? false)
        ) {
            throw new DomainException('Fiscal task does not match local acquisition.');
        }

        $root = $kind === FiscalReceiptKind::Refund ? ($replay['original_payment_ref'] ?? null) : $row->payment_ref;
        if (! is_string($root) || trim($root) === '') {
            throw new DomainException('Missing original fiscal payment reference.');
        }

        return [$row->payment_ref, $root];
    }

    /**
     * M5: Build authenticated fiscal request context.
     * Selects `'lookup'` credentials FIRST whenever `provider_receipt_id` is present (regardless of sale/refund kind!).
     *
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $payload
     * @return array{intent: FiscalIntentRecord, merchantRevision: MerchantRevision, credentials: ResolvedCredentials, route: FiscalRoute}
     */
    private function resolveFiscalContext(string $sellerRef, array $task, array $payload): array
    {
        if ($this->fiscalContextResolver !== null) {
            return ($this->fiscalContextResolver)($sellerRef, $payload);
        }

        if ($this->credentials === null || $this->merchants === null) {
            throw new DomainException('EdufyMerchantCredentials and MerchantRegistry are required to build authenticated fiscal requests.');
        }

        $externalId = (string) ($payload['external_id'] ?? $task['task_id'] ?? '');
        $operationRef = (string) ($payload['operation_ref'] ?? $payload['payment_ref'] ?? '');
        $rawKind = $payload['receiptKind'] ?? $payload['receipt_kind'] ?? 'sale';
        $receiptKind = is_string($rawKind) ? FiscalReceiptKind::tryFrom($rawKind) : null;
        $expectedReceiptKind = array_key_exists('operation', $payload) ? match ($payload['operation']) {
            'charge', 'capture' => FiscalReceiptKind::Sale,
            'refund' => FiscalReceiptKind::Refund,
            default => null,
        } : $receiptKind;
        if ($receiptKind === null || $receiptKind !== $expectedReceiptKind) {
            throw new DomainException('Unknown or inconsistent fiscal receipt kind and operation.');
        }

        if (array_key_exists('money', $payload)) {
            $minor = $payload['money']['minor'] ?? null;
            $currency = $payload['money']['currency'] ?? null;
            if (! is_string($minor) || (int) $minor <= 0 || (string) (int) $minor !== $minor
                || ! is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1
            ) {
                throw new DomainException('Invalid canonical fiscal money.');
            }
            $amountMinor = (int) $minor;
        } else {
            $amountMinor = isset($payload['amount_minor']) && is_numeric($payload['amount_minor']) ? (int) $payload['amount_minor'] : 0;
            $currency = (string) ($payload['currency'] ?? 'RUB');
        }

        if ($operationRef === '' && array_key_exists('external_payment_ref', $payload)) {
            [$operationRef, $rootOperationRef] = $this->fiscalPaymentRefs(
                $sellerRef,
                is_string($task['causation_ref'] ?? null) ? $task['causation_ref'] : null,
                $payload,
                $receiptKind,
                $amountMinor,
                $currency,
            );
        } else {
            $rootOperationRef = (string) ($payload['root_operation_ref'] ?? $payload['original_payment_ref'] ?? $operationRef);
        }
        if ($externalId === '' || $operationRef === '' || $amountMinor <= 0) {
            throw new DomainException('fiscalize task payload requires external_id, operation_ref, and positive amount_minor.');
        }

        $namespace = $this->hostConfigValue('edufy-billing-host.execution.callback_namespace', 'checkout');
        $scope = new ExecutionScope(
            $this->config->installationRef,
            $sellerRef,
            $this->vaultEnvironment(),
            (string) $namespace,
        );
        // Rust fiscal tasks carry no merchant revision. ATOL needs its own host binding.
        $revisionRef = (string) ($payload['merchant_revision_ref']
            ?? $this->hostConfigValue('edufy-billing-host.execution.fiscal_merchant_revision', null)
            ?? getenv('EDUFY_FISCAL_MERCHANT_REVISION'));
        if ($revisionRef === '') {
            throw new DomainException('Merchant revision reference is required for fiscalization.');
        }

        $merchantRevision = $this->merchants->forAdmission($scope, $revisionRef);
        $hasProviderReceiptId = is_string($payload['provider_receipt_id'] ?? null) && trim($payload['provider_receipt_id']) !== '';

        // M5: Recovery (`findReceipt`) ALWAYS requires `lookup` credentials regardless of sale vs refund!
        $purpose = $hasProviderReceiptId
            ? 'lookup'
            : (in_array($receiptKind, [FiscalReceiptKind::Refund, FiscalReceiptKind::CorrectionRefund], true) ? 'refund' : 'new');

        $credentials = $this->credentials->resolve($merchantRevision, $purpose);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $payloadSnapshot = is_array($payload['payload_snapshot'] ?? null) ? $payload['payload_snapshot'] : $payload;
        $payloadDigest = hash('sha256', json_encode($payloadSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $intent = new FiscalIntentRecord(
            id: (int) ($payload['intent_id'] ?? 1),
            intentRef: (string) ($payload['intent_ref'] ?? 'fiscal:'.$externalId),
            scope: $scope,
            executionProfile: (string) ($payload['execution_profile'] ?? 'remote-billium'),
            economicEffectRef: (string) ($payload['economic_effect_ref'] ?? $operationRef),
            rootOperationRef: $rootOperationRef,
            operationRef: $operationRef,
            receiptKind: $receiptKind,
            correctionRevision: (int) ($payload['correction_revision'] ?? 0),
            parentFiscalIntentRef: is_string($payload['parent_fiscal_intent_ref'] ?? null) ? $payload['parent_fiscal_intent_ref'] : null,
            externalId: $externalId,
            fiscalRoute: FiscalRoute::FiscalDriver,
            driverId: $this->fiscalDriver?->driverId() ?? 'atol',
            driverContractVersion: $this->fiscalDriver?->contractVersion() ?? 'atol.v5',
            callbackTrustStrategy: FiscalCallbackTrustStrategy::HmacSignature,
            merchantRevisionRef: $merchantRevision->revisionRef,
            merchantAccountRef: $merchantRevision->merchantAccountRef,
            providerEvidenceRef: (string) ($payload['provider_evidence_ref'] ?? 'evidence:'.$externalId),
            policyVersion: (int) ($payload['policy_version'] ?? 1),
            policyDigest: (string) ($payload['policy_digest'] ?? hash('sha256', 'atol.v5')),
            amount: new Money($amountMinor, Currency::of($currency)),
            exceptional: false,
            exposureProvenance: [],
            payloadSnapshot: $payloadSnapshot,
            payloadDigest: $payloadDigest,
            state: FiscalIntentState::Prepared,
            providerReceiptId: $hasProviderReceiptId ? (string) $payload['provider_receipt_id'] : null,
            fiscalDocumentNumber: null,
            lastErrorCode: null,
            lookupAttempts: 0,
            nextLookupAt: null,
            createdAt: $now,
            updatedAt: $now,
        );

        return [
            'intent' => $intent,
            'merchantRevision' => $merchantRevision,
            'credentials' => $credentials,
            'route' => FiscalRoute::FiscalDriver,
        ];
    }

    /**
     * B3: Require durable, matching local acquisition and execution evidence BEFORE real PSP egress.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function verifyLocalAdmissionForDispatch(
        string $sellerRef,
        int $currentEpoch,
        array $payload,
        string $operationKind,
        string $executionId,
        int $amountMinor,
        string $currency,
        string $provider,
    ): array {
        $db = $this->dbOrNull();
        if ($db === null) {
            throw new DomainException('Database connection is required to verify local acquisition admission before PSP dispatch.');
        }

        $acqId = is_string($payload['acquisition_id'] ?? null) ? trim($payload['acquisition_id']) : '';
        $opRef = (string) ($payload['operation_ref'] ?? $payload['refund_ref'] ?? $payload['payment_ref'] ?? '');
        if ($acqId === '' && $opRef === '') {
            throw new DomainException('dispatch_payment task requires acquisition_id or operation_ref.');
        }

        $table = $this->acquisitionsTable($db);
        $query = $db->table($table)->where('seller_ref', $sellerRef);
        if ($acqId !== '') {
            $query->where('acquisition_id', $acqId);
        } else {
            $query->where('payment_ref', $opRef);
        }
        $row = $query->first();
        if ($row === null) {
            throw new DomainException('Admitted local acquisition record is absent; real PSP dispatch rejected.');
        }

        $rowArr = (array) $row;
        $replay = BilliumRustPaymentFacade::decodeReplayPayload($rowArr['replay_payload'] ?? []);

        if ((bool) ($rowArr['shadow_only'] ?? false) || (bool) ($replay['shadow_only'] ?? false)) {
            throw new LogicException('Shadow-originated local acquisition cannot dispatch real PSP payments.');
        }

        if ((int) ($rowArr['authority_epoch'] ?? 0) !== $currentEpoch) {
            throw new DomainException('Local acquisition authority_epoch does not match current seller epoch.');
        }

        $expectedKind = $operationKind === 'refund'
            ? BilliumRustPaymentFacade::KIND_REFUND
            : BilliumRustPaymentFacade::KIND_ACQUIRING;
        if ((string) ($rowArr['acquisition_kind'] ?? '') !== $expectedKind) {
            throw new DomainException('Local acquisition kind does not match dispatch_payment operation_kind.');
        }

        $state = (string) ($rowArr['state'] ?? '');
        $hasPersistedVerified = is_array($replay['verified_dispatch'] ?? null)
            && is_string($rowArr['external_payment_ref'] ?? null)
            && $rowArr['external_payment_ref'] !== '';
        // B3: Compensation intent is an explicit prohibition on forward PSP dispatch; preserve already-recorded
        // provider evidence for reconciliation without ever initiating a new payment.
        $hasCompensation = is_array($replay['compensation_intent'] ?? null)
            || is_array($replay['compensation_evidence'] ?? null)
            || $state === 'compensated';
        if ($hasCompensation && ! $hasPersistedVerified) {
            throw new DomainException('Compensation intent is recorded on local acquisition; forward PSP dispatch is prohibited.');
        }
        $allowedStates = $hasPersistedVerified
            ? ['admitted', 'dispatched', 'unknown', 'succeeded', 'failed', 'compensated']
            : ['admitted', 'dispatched', 'unknown'];
        if (! in_array($state, $allowedStates, true)) {
            throw new DomainException("Local acquisition state '{$state}' is not authorized for PSP dispatch.");
        }

        $storedExecId = is_string($rowArr['execution_id'] ?? null) && $rowArr['execution_id'] !== ''
            ? $rowArr['execution_id']
            : null;
        $replayExecId = is_string($replay['execution_id'] ?? null) && $replay['execution_id'] !== ''
            ? $replay['execution_id']
            : null;
        if ($storedExecId !== null) {
            if ($storedExecId !== $executionId) {
                throw new DomainException('Local acquisition execution_id does not match dispatch_payment task.');
            }
        } elseif ($state !== 'unknown' || $replayExecId !== $executionId) {
            throw new DomainException('Unbound execution_id on local acquisition; PSP dispatch rejected.');
        }

        if ($opRef !== '' && (string) ($rowArr['payment_ref'] ?? '') !== $opRef) {
            throw new DomainException('Local acquisition payment_ref does not match dispatch_payment task.');
        }
        if ((int) ($replay['amount_minor'] ?? 0) !== $amountMinor) {
            throw new DomainException('Local acquisition amount_minor does not match dispatch_payment task.');
        }
        if ((string) ($replay['currency'] ?? '') !== $currency) {
            throw new DomainException('Local acquisition currency does not match dispatch_payment task.');
        }
        if (is_string($replay['provider'] ?? null) && $replay['provider'] !== '' && $replay['provider'] !== $provider) {
            throw new DomainException('Local acquisition provider does not match dispatch_payment task.');
        }
        if ($operationKind === 'refund') {
            $expectedOrig = (string) ($payload['original_payment_ref'] ?? '');
            if ($expectedOrig === '' || (string) ($replay['original_payment_ref'] ?? '') !== $expectedOrig) {
                throw new DomainException('Local refund acquisition original_payment_ref does not match task.');
            }
        }

        return [$rowArr, $replay];
    }

    /**
     * B3: Coordinate forward PSP dispatch with competing compensation transitions via seller-scoped CAS
     * BEFORE acquiring a DispatchTicket or sending any provider request.
     *
     * @param  array<string, mixed>  $localRow
     * @param  array<string, mixed>  $localReplay
     * @return array<string, mixed>
     */
    private function claimAcquisitionForDispatch(
        string $sellerRef,
        array $localRow,
        array $localReplay,
        string $executionId,
        string $taskId,
    ): array {
        $db = $this->dbOrNull();
        if ($db === null) {
            throw new DomainException('Database connection is required to claim local acquisition before PSP dispatch.');
        }

        $table = $this->acquisitionsTable($db);
        $acquisitionId = (string) ($localRow['acquisition_id'] ?? '');
        $expectedVersion = (int) ($localRow['version'] ?? 0);
        $currentState = (string) ($localRow['state'] ?? '');
        if ($acquisitionId === '' || $expectedVersion < 1) {
            throw new DomainException('Invalid local acquisition metadata for dispatch CAS claim.');
        }
        if (is_array($localReplay['compensation_intent'] ?? null)
            || is_array($localReplay['compensation_evidence'] ?? null)
            || $currentState === 'compensated'
            || (($localReplay['dispatch_claim']['status'] ?? null) === 'released_verified_absent')
        ) {
            throw new DomainException('Compensation intent is recorded on local acquisition; forward PSP dispatch is prohibited.');
        }
        if (isset($localReplay['dispatch_claim']['attempt'])) {
            throw new DomainException('A writer-admitted attempt is still awaiting provider resolution.');
        }
        if (is_array($localReplay['verified_dispatch'] ?? null)) {
            throw new DomainException('Local acquisition already holds verified dispatch evidence; aborting duplicate PSP claim.');
        }

        $allowedFrom = ['admitted', 'dispatched', 'unknown'];
        if (! in_array($currentState, $allowedFrom, true)) {
            throw new DomainException("Local acquisition state '{$currentState}' cannot be claimed for PSP dispatch.");
        }

        // B3: Transition atomically into `dispatched` with an active `dispatch_claim`.
        // `ALLOWED_TRANSITIONS['unknown']` and `ALLOWED_TRANSITIONS['compensated']` exclude `dispatched`,
        // making dispatch ownership and compensation mutually exclusive at BOTH the SQL CAS and reconciler layers!
        $targetState = 'dispatched';
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
        $claimedReplay = $localReplay;
        $claimedReplay['dispatch_claim'] = [
            'execution_id' => $executionId,
            'task_id' => $taskId,
            'claimed_at' => $now,
            'status' => 'active',
        ];
        $encodedReplay = json_encode($claimedReplay, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $sql = sprintf(
            'UPDATE %s SET state = ?, execution_id = ?, replay_payload = ?, version = version + 1, updated_at = ? WHERE acquisition_id = ? AND seller_ref = ? AND version = ? AND state IN (?, ?, ?)',
            $table,
        );
        $affected = $db->affectingStatement($sql, [
            $targetState,
            $executionId,
            $encodedReplay,
            $now,
            $acquisitionId,
            $sellerRef,
            $expectedVersion,
            'admitted',
            'dispatched',
            'unknown',
        ]);

        $reloaded = $db->table($table)
            ->where('acquisition_id', $acquisitionId)
            ->where('seller_ref', $sellerRef)
            ->first();
        if ($affected !== 1 || $reloaded === null) {
            throw new DomainException('Local acquisition dispatch claim lost CAS to a competing transition or compensation.');
        }
        $reloadedArr = (array) $reloaded;
        $reloadedReplay = BilliumRustPaymentFacade::decodeReplayPayload($reloadedArr['replay_payload'] ?? []);
        if ((int) ($reloadedArr['version'] ?? 0) !== ($expectedVersion + 1)
            || (string) ($reloadedArr['state'] ?? '') !== $targetState
            || is_array($reloadedReplay['compensation_intent'] ?? null)
            || is_array($reloadedReplay['compensation_evidence'] ?? null)
            || ($reloadedReplay['dispatch_claim']['execution_id'] ?? null) !== $executionId
            || ($reloadedReplay['dispatch_claim']['status'] ?? null) !== 'active'
        ) {
            throw new DomainException('Local acquisition dispatch claim was superseded by a competing transition or compensation.');
        }

        return $reloadedArr;
    }

    /**
     * M2: If a verified provider dispatch result was already durably persisted locally prior to a
     * worker crash before `completeHostTask()`, reuse it safely on task re-lease.
     *
     * @param  array<string, mixed>  $localRow
     * @param  array<string, mixed>  $localReplay
     * @return array<string, mixed>|null
     */
    private function tryResumePersistedDispatch(
        array $localRow,
        array $localReplay,
        string $provider,
        string $operationKind,
        string $executionId,
        int $amountMinor,
        string $currency,
    ): ?array {
        $persisted = $localReplay['verified_dispatch'] ?? null;
        $extRef = $localRow['external_payment_ref'] ?? null;
        if (! is_array($persisted)
            || ! is_string($extRef) || $extRef === ''
            || ($persisted['external_payment_ref'] ?? null) !== $extRef
            || ($persisted['execution_id'] ?? null) !== $executionId
            || (int) ($persisted['verified_amount_minor'] ?? 0) !== $amountMinor
            || (string) ($persisted['verified_currency'] ?? '') !== $currency
        ) {
            return null;
        }

        return [
            ...self::paymentFact((string) ($persisted['provider_status'] ?? 'pending'), $operationKind, $amountMinor, $currency),
            'provider' => $provider,
            'execution_id' => $executionId,
            'external_payment_ref' => $extRef,
            'provider_evidence_digest' => (string) ($persisted['provider_evidence_digest'] ?? ''),
            'confirmation_url' => is_string($localRow['confirmation_url'] ?? null) && $localRow['confirmation_url'] !== ''
                ? $localRow['confirmation_url']
                : ($persisted['confirmation_url'] ?? null),
            '_already_persisted' => true,
        ];
    }

    /**
     * B3: Construct and authenticate a signed `DispatchTicket` via `WriterAdmission` for `EdufyDispatchEgress::invoke()`.
     *
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $localRow
     * @param  array{scope: ExecutionScope, revisionRef: string, accountRef: string, capabilities: CapabilitySnapshot, resolvedCredentials: ResolvedCredentials}  $merchantContext
     * @return array{0: DispatchTicket, 1: DriverRequest}
     */
    private function issueDispatchTicket(
        string $sellerRef,
        int $currentEpoch,
        array $task,
        array $payload,
        array $localRow,
        string $operationKind,
        string $operationRef,
        string $executionId,
        int $amountMinor,
        string $currency,
        array $merchantContext,
    ): array {
        $writer = $this->writer ?? throw new LogicException('WriterAdmission is required for real PSP dispatch.');
        $effectKind = $operationKind === 'refund' ? EffectKind::Refund : EffectKind::Charge;
        $money = new Money($amountMinor, Currency::of($currency));
        $scope = $merchantContext['scope'];
        $cap = $merchantContext['capabilities'];
        $rootOpRef = $operationKind === 'refund'
            ? (string) ($payload['original_payment_ref'] ?? $operationRef)
            : $operationRef;
        $businessIntentRef = (string) ($payload['intent_ref'] ?? ('intent:'.$operationRef));
        $semanticDigest = hash('sha256', json_encode([
            $sellerRef,
            $currentEpoch,
            (string) ($localRow['acquisition_id'] ?? ''),
            $operationRef,
            $executionId,
            $amountMinor,
            $currency,
        ], JSON_THROW_ON_ERROR));

        $binding = new FrozenBinding(
            scope: $scope,
            executionProfile: 'remote-billium',
            businessIntentRef: $businessIntentRef,
            rootOperationRef: $rootOpRef,
            merchantRevisionRef: $merchantContext['revisionRef'],
            merchantAccountRef: $merchantContext['accountRef'],
            driverId: 'yookassa',
            driverContractVersion: 'yookassa.v1',
            capabilityDigest: $cap->digest,
            semanticDigest: $semanticDigest,
            canonicalizationVersion: 'jcs.v1',
            collectionAuthorizationRef: null,
            sourceContext: 'checkout',
        );

        $attemptRef = (string) ($task['task_id'] ?? $executionId);
        $leaseFence = max(1, (int) ($localRow['version'] ?? 1));
        $dispatchRequest = new DispatchRequest(
            scope: $scope,
            operationRef: $operationRef,
            attemptRef: $attemptRef,
            providerReference: $executionId,
            kind: $effectKind,
            amount: $money,
            bindingDigest: AuthorityClaims::bindingDigest($binding),
            capabilityDigest: $cap->digest,
            ownerSessionRef: 'billium-rust-spi-worker:'.$sellerRef,
            localSessionEpoch: $currentEpoch,
            authorityEpoch: $currentEpoch,
            deploymentGeneration: 1,
            attachmentGeneration: 1,
            leaseFence: $leaseFence,
            audience: 'yookassa.dispatch',
        );

        $ticket = $writer->ticket($dispatchRequest);
        $permit = new DispatchDecision(
            operationRef: $operationRef,
            attemptRef: $attemptRef,
            leaseFence: $leaseFence,
            sessionEpoch: $currentEpoch,
            ticketRef: $ticket->ticketRef,
            egressFenceRef: $ticket->egressFenceRef,
            collectionDispatchPermitRef: null,
            immutableRequestDigest: $semanticDigest,
            requestDeadlineAt: $ticket->expiresAt,
        );

        $driverRequest = new DriverRequest(
            permit: $permit,
            binding: $binding,
            capabilities: $cap,
            amount: $money,
            providerReference: $executionId,
            credentials: $merchantContext['resolvedCredentials'],
        );

        return [$ticket, $driverRequest];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: array{shopId: string, secretKey: string, returnUrl?: string, method?: string}, 1: array{scope: ExecutionScope, revisionRef: string, accountRef: string, capabilities: CapabilitySnapshot, resolvedCredentials: ResolvedCredentials}}
     */
    private function resolveMerchantAuth(string $sellerRef, string $provider, string $operationKind, array $payload): array
    {
        $namespace = (string) $this->hostConfigValue('edufy-billing-host.execution.callback_namespace', 'checkout');
        $scope = new ExecutionScope($this->config->installationRef, $sellerRef, $this->vaultEnvironment(), $namespace);
        $purpose = $operationKind === 'refund' ? 'refund' : 'new';

        if ($this->merchantAuthResolver !== null) {
            $auth = ($this->merchantAuthResolver)($sellerRef, $provider, $operationKind, $payload);
            $revisionRef = (string) ($payload['merchant_revision_ref'] ?? 'rev:yookassa:default');
            $accountRef = (string) ($auth['merchantAccountRef'] ?? ('merchant:'.$sellerRef.':'.$auth['shopId']));
            $cap = $this->defaultYooKassaCapabilities($accountRef);
            $resolvedCreds = new ResolvedCredentials(
                merchantAccountRef: $accountRef,
                credentialVersionRef: 'v1',
                secretRef: new SecretRef('secret://edufy/yookassa/'.preg_replace('/[^a-zA-Z0-9_-]+/', '-', $accountRef)),
                purpose: $purpose,
                expiresAt: new DateTimeImmutable('+5 minutes', new DateTimeZone('UTC')),
                continuityProofRef: 'proof:'.$revisionRef,
            );
            $merchantContext = [
                'scope' => $scope,
                'revisionRef' => $revisionRef,
                'accountRef' => $accountRef,
                'capabilities' => $cap,
                'resolvedCredentials' => $resolvedCreds,
            ];
        } elseif ($this->credentials !== null && $this->merchants !== null) {
            $revisionRef = (string) ($payload['merchant_revision_ref']
                ?? $this->hostConfigValue('edufy-billing-host.execution.checkout_merchant_revision', ''));
            if ($revisionRef === '') {
                throw new DomainException('Missing checkout_merchant_revision for local merchant credential resolution.');
            }
            $revision = $this->merchants->forAdmission($scope, $revisionRef);
            $resolvedCreds = $this->credentials->resolve($revision, $purpose);
            $auth = $this->credentials->material($resolvedCreds, $revision->merchantAccountRef, $purpose);
            $cap = $this->merchants->capabilities($revision->capabilitySnapshotRef);
            $merchantContext = [
                'scope' => $scope,
                'revisionRef' => $revision->revisionRef,
                'accountRef' => $revision->merchantAccountRef,
                'capabilities' => $cap,
                'resolvedCredentials' => $resolvedCreds,
            ];
        } else {
            throw new DomainException('Local merchant credential resolver is required for YooKassa dispatch.');
        }

        if (! is_string($auth['shopId'] ?? null) || trim($auth['shopId']) === ''
            || ! is_string($auth['secretKey'] ?? null) || trim($auth['secretKey']) === ''
        ) {
            throw new DomainException('Resolved merchant credentials must include non-empty shopId and secretKey.');
        }

        return [$auth, $merchantContext];
    }

    private function defaultYooKassaCapabilities(string $accountRef): CapabilitySnapshot
    {
        $details = new CapabilityDetails(
            version: '1',
            initiateWithIdempotency: true,
            initiateWithoutIdempotency: false,
            idempotencyKeyScope: 'merchant_account',
            idempotencyRetentionSeconds: 86400,
            lookupByProviderId: true,
            lookupVisibility: 'complete',
            lookupRetentionSeconds: 86400,
            captureMode: CaptureMode::None,
            multipleRefund: true,
            refundLookup: true,
            signedCallbacks: false,
            callbackEventIdentity: false,
            callbackEventLookup: false,
            asynchronousStates: true,
            settlementListing: false,
            settlementExport: false,
            disputes: false,
            savedMethod: false,
            recurringConsent: false,
            fiscalPassthrough: true,
            lookupNamespace: 'yookassa',
            referenceSemantics: 'provider_id',
            qualificationManifestRef: 'yookassa.v1',
        );

        return new CapabilitySnapshot(
            snapshotRef: 'cap:'.$accountRef,
            driverId: 'yookassa',
            driverContractVersion: 'yookassa.v1',
            capabilityVersion: '1',
            merchantAccountRef: $accountRef,
            supportedEffects: [EffectKind::Charge, EffectKind::Refund],
            currencies: ['RUB'],
            evidenceMode: ProviderEvidenceMode::CumulativeSnapshot,
            partialCapture: false,
            partialRefund: true,
            partialVoidAuthorization: false,
            authorizationExpiryEvidence: false,
            lookupByReference: false,
            inventoryComplete: false,
            absenceCertification: false,
            idempotencyValidUntil: null,
            qualificationMode: QualificationMode::ProviderVerified,
            qualificationEvidenceRef: 'qual:yookassa:v1',
            digest: hash('sha256', 'yookassa.v1:'.$accountRef),
            details: $details,
        );
    }

    /**
     * B4: Revalidate the exact local Tariffler freeze (by `id`, `space_id`, `state='frozen'`,
     * `reason='checkout_refund'`, canonical `Tariffler\Core\Data\Ref` JSONB `evidence_ref`, and amount)
     * immediately before PSP refund dispatch. Never uses non-JSON SQL LIKE against JSONB.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $localReplay
     */
    private function verifyRefundFreezeForDispatch(string $sellerRef, array $payload, array $localReplay, int $amountMinor): void
    {
        if ($this->refundFreezeVerifier !== null) {
            ($this->refundFreezeVerifier)($sellerRef, $payload);

            return;
        }

        $refundRef = (string) ($payload['refund_ref'] ?? '');
        $freezeToken = is_string($localReplay['freeze_token'] ?? null) ? trim($localReplay['freeze_token']) : '';
        if ($freezeToken === '') {
            throw new DomainException('Local refund freeze identifier is missing; PSP refund dispatch blocked.');
        }

        $db = $this->dbOrNull();
        if ($db === null) {
            throw new DomainException('Refund freeze verifier or DB connection is required before dispatching a refund.');
        }

        $spaceId = is_string($localReplay['tariffler_space_id'] ?? null) && trim($localReplay['tariffler_space_id']) !== ''
            ? trim($localReplay['tariffler_space_id'])
            : (string) $this->hostConfigValue('tariffler.space_id', '');

        $query = $db->table('trf_grant_freezes')
            ->where('id', $freezeToken)
            ->where('state', 'frozen')
            ->where('reason', 'checkout_refund');
        if ($spaceId !== '') {
            $query->where('space_id', $spaceId);
        }

        $freeze = $query->first();
        if ($freeze === null) {
            throw new DomainException('Active refund freeze not found before PSP refund dispatch.');
        }

        $expectedRef = new TarifflerRef('edufy', 'refund', $refundRef);
        $actualRef = BilliumRustPaymentFacade::parseTarifflerRef($freeze->evidence_ref ?? null);
        if ($actualRef === null || $actualRef->key() !== $expectedRef->key()) {
            throw new DomainException('Refund freeze JSONB evidence does not match refund reference.');
        }

        if (isset($freeze->amount_minor) && bccomp((string) $freeze->amount_minor, '0', 0) <= 0) {
            throw new DomainException('Refund freeze amount must be strictly positive.');
        }

        $originalAmount = isset($localReplay['original_amount_minor']) && is_numeric($localReplay['original_amount_minor'])
            ? (int) $localReplay['original_amount_minor']
            : null;
        if ($originalAmount !== null && $amountMinor > $originalAmount) {
            throw new DomainException('Refund dispatch amount exceeds original payment amount.');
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
        $table = $this->acquisitionsTable($db);
        $row = $db->table($table)
            ->where('seller_ref', $sellerRef)
            ->where('payment_ref', $originalPaymentRef)
            ->first();

        return is_string($row->external_payment_ref ?? null) && $row->external_payment_ref !== ''
            ? $row->external_payment_ref
            : null;
    }

    /**
     * M3 & B3: Fail-closed shadow-origin detection. Never swallows DB errors on real egress paths.
     *
     * @param  array<string, mixed>  $payload
     */
    private function isShadowOriginatedTask(string $sellerRef, array $payload): bool
    {
        if (($payload['shadow_only'] ?? false) === true) {
            return true;
        }

        $db = $this->dbOrNull();
        if ($db === null) {
            return false;
        }
        $table = $this->acquisitionsTable($db);
        $acqId = is_string($payload['acquisition_id'] ?? null) ? trim($payload['acquisition_id']) : '';
        $opRef = is_string($payload['operation_ref'] ?? $payload['refund_ref'] ?? null)
            ? trim((string) ($payload['operation_ref'] ?? $payload['refund_ref']))
            : '';

        if ($acqId === '' && $opRef === '') {
            return false;
        }

        $query = $db->table($table)->where('seller_ref', $sellerRef);
        if ($acqId !== '') {
            $query->where('acquisition_id', $acqId);
        } else {
            $query->where('payment_ref', $opRef);
        }

        try {
            $row = $query->first();
        } catch (Throwable $e) {
            if ($this->egress !== null && $this->paymentDispatcher === null) {
                throw new DomainException('Failed to verify local acquisition shadow status before PSP dispatch.', 0, $e);
            }

            return false;
        }

        return $row !== null && (bool) ($row->shadow_only ?? false);
    }

    /**
     * M2 & B5: Durably persist verified dispatch result (`external_payment_ref`, `confirmation_url`,
     * `execution_id`, verified provider evidence in `replay_payload`, and target state) BEFORE
     * calling irreversible `completeHostTask()`. Fails loud on missing row or CAS conflict!
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $result
     */
    private function persistVerifiedDispatchResult(string $sellerRef, array $payload, array $result, int $completionSeq): void
    {
        $acquisitionId = is_string($payload['acquisition_id'] ?? null) ? trim($payload['acquisition_id']) : '';
        if ($this->dispatchResultPersister !== null) {
            ($this->dispatchResultPersister)($sellerRef, $acquisitionId, $result, $completionSeq);

            return;
        }

        $db = $this->dbOrNull();
        if ($db === null) {
            if ($this->paymentDispatcher !== null) {
                return;
            }
            throw new RuntimeException('Database connection is required to durably persist dispatch result before completing Host SPI task.');
        }

        $table = $this->acquisitionsTable($db);
        $opRef = (string) ($payload['operation_ref'] ?? $payload['refund_ref'] ?? '');
        if ($acquisitionId === '' && $opRef === '') {
            if ($this->paymentDispatcher !== null) {
                return;
            }
            throw new RuntimeException('Cannot persist dispatch result without acquisition_id or operation_ref.');
        }

        $providerStatus = (string) ($result['provider_status'] ?? 'pending');
        $targetState = match ($providerStatus) {
            'succeeded', 'captured' => 'succeeded',
            'canceled', 'cancelled', 'failed', 'failed-terminal' => 'failed',
            default => 'dispatched',
        };
        $allowedFrom = BilliumRustPaymentFacade::ALLOWED_TRANSITIONS[$targetState];
        $maxFn = self::isSqlite($db) ? 'MAX' : 'GREATEST';

        // Retry once on benign concurrent version advance (e.g., reconciler moved unknown -> admitted).
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $query = $db->table($table)->where('seller_ref', $sellerRef);
            if ($acquisitionId !== '') {
                $query->where('acquisition_id', $acquisitionId);
            } else {
                $query->where('payment_ref', $opRef);
            }
            $row = $query->first();
            if ($row === null) {
                if ($this->paymentDispatcher !== null) {
                    return;
                }
                throw new RuntimeException("Acquisition row not found for seller '{$sellerRef}' while persisting dispatch result.");
            }

            $existingReplay = BilliumRustPaymentFacade::decodeReplayPayload($row->replay_payload ?? []);
            $verifiedDispatch = [
                'external_payment_ref' => $result['external_payment_ref'] ?? null,
                'execution_id' => $result['execution_id'] ?? ($payload['execution_id'] ?? null),
                'provider_status' => $providerStatus,
                'verified_amount_minor' => $result['verified_amount_minor'] ?? null,
                'verified_currency' => $result['verified_currency'] ?? null,
                'provider_evidence_digest' => $result['provider_evidence_digest'] ?? null,
                'confirmation_url' => $result['confirmation_url'] ?? null,
            ];
            if (is_array($result['_merchant_binding'] ?? null)) {
                $verifiedDispatch['merchant_binding'] = $result['_merchant_binding'];
            }
            if (is_array($result['_frozen_binding'] ?? null)) {
                $verifiedDispatch['frozen_binding'] = $result['_frozen_binding'];
            }
            $existingReplay['verified_dispatch'] = $verifiedDispatch;
            $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
            if (is_array($existingReplay['dispatch_claim'] ?? null)) {
                $existingReplay['dispatch_claim']['status'] = $targetState === 'dispatched' ? 'active' : 'resolved';
                $existingReplay['dispatch_claim']['resolved_provider_status'] = $providerStatus;
                $existingReplay['dispatch_claim']['resolved_at'] = $now;
            }
            $encodedReplay = json_encode($existingReplay, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            // B3: If compensation was started/completed concurrently, preserve the verified provider evidence
            // for reconciliation WITHOUT advancing a compensation-marked row into `dispatched` or `succeeded`.
            $rowState = (string) ($row->state ?? '');
            $hasCompensation = is_array($existingReplay['compensation_intent'] ?? null)
                || is_array($existingReplay['compensation_evidence'] ?? null)
                || $rowState === 'compensated';
            $effectiveState = $hasCompensation ? $rowState : $targetState;
            $effectiveAllowedFrom = $hasCompensation ? [$rowState] : $allowedFrom;

            $setClauses = [
                'state = ?',
                "min_required_seq = {$maxFn}(min_required_seq, ?)",
                'version = version + 1',
                'replay_payload = ?',
                'updated_at = ?',
            ];
            $bindings = [$effectiveState, max(0, $completionSeq), $encodedReplay, $now];

            $execId = is_string($result['execution_id'] ?? null) && $result['execution_id'] !== ''
                ? $result['execution_id']
                : (is_string($payload['execution_id'] ?? null) && $payload['execution_id'] !== '' ? $payload['execution_id'] : null);
            if ($execId !== null) {
                $setClauses[] = 'execution_id = ?';
                $bindings[] = $execId;
            }
            if (is_string($result['external_payment_ref'] ?? null) && $result['external_payment_ref'] !== '') {
                $setClauses[] = 'external_payment_ref = ?';
                $bindings[] = $result['external_payment_ref'];
            }
            if (is_string($result['confirmation_url'] ?? null) && $result['confirmation_url'] !== '') {
                $setClauses[] = 'confirmation_url = ?';
                $bindings[] = $result['confirmation_url'];
            }

            $placeholders = implode(', ', array_fill(0, count($effectiveAllowedFrom), '?'));
            $sql = sprintf(
                'UPDATE %s SET %s WHERE acquisition_id = ? AND seller_ref = ? AND version = ? AND state IN (%s)',
                $table,
                implode(', ', $setClauses),
                $placeholders,
            );
            $bindings = array_merge($bindings, [(string) $row->acquisition_id, $sellerRef, (int) $row->version], $effectiveAllowedFrom);
            $affected = $db->affectingStatement($sql, $bindings);
            if ($affected === 1) {
                return;
            }
        }

        throw new RuntimeException('CAS conflict while persisting verified dispatch result; aborting before completeHostTask.');
    }

    /**
     * M2: Advance monotonic `min_required_seq` after Rust acknowledges `completeHostTask`.
     *
     * @param  array<string, mixed>  $payload
     */
    private function advanceAcquisitionMinSeq(string $sellerRef, array $payload, int $completionSeq): void
    {
        if ($this->dispatchResultPersister !== null) {
            return;
        }
        $db = $this->dbOrNull();
        if ($db === null) {
            return;
        }
        $acqId = is_string($payload['acquisition_id'] ?? null) ? trim($payload['acquisition_id']) : '';
        $opRef = (string) ($payload['operation_ref'] ?? $payload['refund_ref'] ?? '');
        if ($acqId === '' && $opRef === '') {
            return;
        }
        $table = $this->acquisitionsTable($db);
        $maxFn = self::isSqlite($db) ? 'MAX' : 'GREATEST';
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
        if ($acqId !== '') {
            $db->affectingStatement(
                "UPDATE {$table} SET min_required_seq = {$maxFn}(min_required_seq, ?), updated_at = ? WHERE acquisition_id = ? AND seller_ref = ?",
                [$completionSeq, $now, $acqId, $sellerRef],
            );
        } else {
            $db->affectingStatement(
                "UPDATE {$table} SET min_required_seq = {$maxFn}(min_required_seq, ?), updated_at = ? WHERE payment_ref = ? AND seller_ref = ?",
                [$completionSeq, $now, $opRef, $sellerRef],
            );
        }
    }

    /** @param array<string, mixed> $payload */
    private function recordDiscrepancy(string $sellerRef, string $operationRef, array $payload, string $reason): void
    {
        $db = $this->dbOrNull();
        if ($db !== null) {
            self::recordProviderDiscrepancy($db, $sellerRef, $operationRef, $payload, $reason);
        }
    }

    /** @param array<string, mixed> $payload */
    public static function recordProviderDiscrepancy(ConnectionInterface $db, string $sellerRef, string $operationRef, array $payload, string $reason): void
    {
        try {
            $table = self::isSqlite($db) ? 'bil_payment_reconcile_projections' : 'commerce.bil_payment_reconcile_projections';
            $plain = 'bil_payment_reconcile_projections';
            if (! self::hasProjectionTable($db, $table, $plain)) {
                return;
            }
            $invoiceRef = (string) ($payload['invoice_ref'] ?? ('invoice:'.$operationRef));
            $accountRef = (string) ($payload['billing_account_ref'] ?? 'unknown');
            $currency = (string) ($payload['currency'] ?? 'RUB');
            $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
            $exists = $db->table($table)
                ->where('seller_ref', $sellerRef)
                ->where('operation_ref', $operationRef)
                ->where('invoice_ref', $invoiceRef)
                ->first();
            if ($exists !== null) {
                $db->table($table)
                    ->where('seller_ref', $sellerRef)
                    ->where('operation_ref', $operationRef)
                    ->where('invoice_ref', $invoiceRef)
                    ->update([
                        'has_open_discrepancy' => true,
                        'evidence_ref' => 'discrepancy:'.$reason,
                        'updated_at' => $now,
                    ]);
            } else {
                $db->table($table)->insert([
                    'seller_ref' => $sellerRef,
                    'operation_ref' => $operationRef,
                    'billing_account_ref' => $accountRef,
                    'invoice_ref' => $invoiceRef,
                    'currency' => $currency,
                    'captured_minor' => 0,
                    'refunded_minor' => 0,
                    'allocated_minor' => 0,
                    'observed_state' => 'discrepancy',
                    'execution_state' => 'discrepancy',
                    'evidence_ref' => 'discrepancy:'.$reason,
                    'has_open_discrepancy' => true,
                    'source_seq' => 1,
                    'updated_at' => $now,
                ]);
            }
        } catch (Throwable) {
            // Best-effort local discrepancy marker; caller always throws DomainException.
        }
    }

    /** @return array<string, mixed> */
    private function loadLocalReplayByInvoice(string $sellerRef, string $invoiceRef): array
    {
        if ($invoiceRef === '') {
            return [];
        }
        $db = $this->dbOrNull();
        if ($db === null) {
            return [];
        }
        try {
            $row = $db->table($this->acquisitionsTable($db))
                ->where('seller_ref', $sellerRef)
                ->where('invoice_ref', $invoiceRef)
                ->first();

            return $row !== null ? BilliumRustPaymentFacade::decodeReplayPayload($row->replay_payload ?? []) : [];
        } catch (Throwable) {
            return [];
        }
    }

    private function persistDocumentProjection(
        string $sellerRef,
        string $legalDocumentRef,
        string $billingAccountRef,
        string $economicRef,
        string $documentType,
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
        try {
            $table = self::isSqlite($db) ? 'bil_document_projections' : 'commerce.bil_document_projections';
            if (! self::hasProjectionTable($db, $table, 'bil_document_projections')) {
                return;
            }
            $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');

            // M4b.2: Atomic conditional update strictly limited to mutable pre-issuance states
            // (`draft`, `rendered`) with non-regressing sequence. Never overwrites `issued`, `voided`,
            // `cancelled`, `superseded`, `failed`, or newer projections!
            $affected = $db->affectingStatement(
                "UPDATE {$table} SET status = 'rendered', vaulter_file_ref = ?, pdf_sha256 = ?, source_seq = ?, updated_at = ? "
                .'WHERE seller_ref = ? AND legal_document_ref = ? AND economic_ref = ? AND billing_account_ref = ? AND document_type = ? '
                ."AND status IN ('draft', 'rendered') AND source_seq <= ?",
                [
                    $vaulterFileRef,
                    $pdfSha256,
                    $sourceSeq,
                    $now,
                    $sellerRef,
                    $legalDocumentRef,
                    $economicRef,
                    $billingAccountRef,
                    $documentType,
                    $sourceSeq,
                ],
            );
            if ($affected === 1) {
                return;
            }

            $existing = $db->table($table)
                ->where('seller_ref', $sellerRef)
                ->where('legal_document_ref', $legalDocumentRef)
                ->first();
            if ($existing === null) {
                $db->table($table)->insert([
                    'seller_ref' => $sellerRef,
                    'legal_document_ref' => $legalDocumentRef,
                    'billing_account_ref' => $billingAccountRef,
                    'economic_ref' => $economicRef,
                    'document_type' => $documentType,
                    'status' => 'rendered',
                    'currency' => $currency,
                    'total_minor' => $totalMinor,
                    'vaulter_file_ref' => $vaulterFileRef,
                    'pdf_sha256' => $pdfSha256,
                    'source_seq' => $sourceSeq,
                    'updated_at' => $now,
                ]);
            }
        } catch (Throwable) {
            // Document projection update is best-effort when running without projection tables or on concurrent insert race.
        }
    }

    /**
     * M4b.1: Query Rust's authoritative `DocumentsClient::listLegalDocuments()` stream to confirm
     * that Rust actually recorded the issued legal document (distinguishing `caps.documents` enabled
     * from receivables-only render completion and enabling lost-acknowledgement recovery), then
     * atomically promote the local projection if eligible.
     *
     * @param  array<string, mixed>  $legalDocument
     * @return array{promoted: bool, issued_seq: ?int, error: bool}
     */
    private function verifyAndPromoteIssuedDocument(
        string $sellerRef,
        int $authorityEpoch,
        array $legalDocument,
        int $minExpectedSeq = 1,
    ): array {
        $accountRef = is_string($legalDocument['accountRef'] ?? null) ? trim($legalDocument['accountRef']) : '';
        $documentType = is_string($legalDocument['documentType'] ?? null) ? trim($legalDocument['documentType']) : '';
        $legalDocumentRef = is_string($legalDocument['legalDocumentRef'] ?? null) ? trim($legalDocument['legalDocumentRef']) : '';
        $economicRef = is_string($legalDocument['economicRef'] ?? null) ? trim($legalDocument['economicRef']) : '';
        if ($this->documents === null
            || $accountRef === ''
            || $documentType === ''
            || $legalDocumentRef === ''
            || $economicRef === ''
            || $minExpectedSeq < 1
        ) {
            return ['promoted' => false, 'issued_seq' => null, 'error' => false];
        }

        $filters = [
            'legalDocumentRef' => $legalDocumentRef,
            'economicRef' => $economicRef,
            'documentType' => $documentType,
        ];

        $afterSeq = 0;
        $latestMatch = null;
        $latestSeq = 0;
        $pageLimit = 50;

        try {
            for ($pageIdx = 0; $pageIdx < 10; $pageIdx++) {
                $page = $this->documents->listLegalDocuments(
                    sellerRef: $sellerRef,
                    authorityEpoch: $authorityEpoch,
                    accountRef: $accountRef,
                    filters: $filters,
                    afterSeq: $afterSeq,
                    limit: $pageLimit,
                );
                $docs = is_array($page['documents'] ?? null) ? $page['documents'] : [];
                $maxPageSeq = $afterSeq;
                foreach ($docs as $doc) {
                    if (! is_array($doc)) {
                        continue;
                    }
                    $rawSeq = $doc['journal_seq'] ?? null;
                    if (! is_int($rawSeq) && ! (is_string($rawSeq) && ctype_digit($rawSeq))) {
                        continue;
                    }
                    $seq = (int) $rawSeq;
                    if ($seq < 1) {
                        continue;
                    }
                    if ($seq > $maxPageSeq) {
                        $maxPageSeq = $seq;
                    }
                    if (($doc['seller_ref'] ?? null) !== $sellerRef
                        || ($doc['accountRef'] ?? null) !== $accountRef
                        || ($doc['legalDocumentRef'] ?? null) !== $legalDocumentRef
                        || ($doc['economicRef'] ?? null) !== $economicRef
                        || ($doc['documentType'] ?? null) !== $documentType
                    ) {
                        continue;
                    }
                    if ($seq >= $latestSeq) {
                        $latestSeq = $seq;
                        $latestMatch = $doc;
                    }
                }
                if (count($docs) < $pageLimit || $maxPageSeq <= $afterSeq) {
                    break;
                }
                $afterSeq = $maxPageSeq;
            }
        } catch (Throwable) {
            return ['promoted' => false, 'issued_seq' => null, 'error' => true];
        }

        if ($latestMatch === null || $latestSeq < $minExpectedSeq) {
            return ['promoted' => false, 'issued_seq' => null, 'error' => false];
        }
        $remoteStatus = isset($latestMatch['status']) && is_string($latestMatch['status'])
            ? strtolower(trim($latestMatch['status']))
            : 'issued';
        if ($remoteStatus !== 'issued') {
            return ['promoted' => false, 'issued_seq' => null, 'error' => false];
        }

        $promoted = $this->markDocumentProjectionIssued(
            sellerRef: $sellerRef,
            legalDocumentRef: $legalDocumentRef,
            economicRef: $economicRef,
            billingAccountRef: $accountRef,
            documentType: $documentType,
            issuedSeq: $latestSeq,
        );

        return ['promoted' => $promoted, 'issued_seq' => $promoted ? $latestSeq : null, 'error' => false];
    }

    /**
     * M4b.1: Before ATOL fiscalization, check if the target payment's legal document projection is
     * stranded in `rendered` (e.g., after a lost `completeHostTask()` acknowledgement) and reconcile
     * it against Rust's authoritative `listLegalDocuments()` stream.
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(float): void  $guardLease
     */
    private function reconcileRenderedDocumentForFiscal(
        string $sellerRef,
        int $authorityEpoch,
        array $payload,
        FiscalIntentRecord $intent,
        Closure $guardLease,
    ): void {
        $db = $this->dbOrNull();
        if ($db === null || $this->documents === null) {
            return;
        }
        $docTable = self::isSqlite($db) ? 'bil_document_projections' : 'commerce.bil_document_projections';
        if (! self::hasProjectionTable($db, $docTable, 'bil_document_projections')) {
            return;
        }

        $economicRef = is_string($payload['invoice_ref'] ?? null) ? trim($payload['invoice_ref']) : '';

        if ($economicRef === '') {
            $acqTable = $this->acquisitionsTable($db);
            $acq = $db->table($acqTable)
                ->where('seller_ref', $sellerRef)
                ->where('payment_ref', $intent->rootOperationRef)
                ->where('shadow_only', false)
                ->first();
            if ($acq !== null) {
                $replay = BilliumRustPaymentFacade::decodeReplayPayload($acq->replay_payload ?? []);
                if (($acq->acquisition_kind ?? '') === BilliumRustPaymentFacade::KIND_REFUND
                    && is_string($replay['original_payment_ref'] ?? null)
                    && $replay['original_payment_ref'] !== ''
                ) {
                    $origAcq = $db->table($acqTable)
                        ->where('seller_ref', $sellerRef)
                        ->where('payment_ref', $replay['original_payment_ref'])
                        ->where('shadow_only', false)
                        ->first();
                    if ($origAcq !== null && is_string($origAcq->invoice_ref ?? null)) {
                        $economicRef = trim($origAcq->invoice_ref);
                    }
                } elseif (is_string($acq->invoice_ref ?? null)) {
                    $economicRef = trim($acq->invoice_ref);
                }
            }
        }

        if ($economicRef === '') {
            return;
        }

        $renderedRows = $db->table($docTable)
            ->where('seller_ref', $sellerRef)
            ->where('economic_ref', $economicRef)
            ->where('status', 'rendered')
            ->get();

        foreach ($renderedRows as $row) {
            $guardLease(self::MIN_OPERATION_LEASE_SECONDS);
            $this->verifyAndPromoteIssuedDocument(
                $sellerRef,
                $authorityEpoch,
                [
                    'accountRef' => (string) ($row->billing_account_ref ?? ''),
                    'documentType' => (string) ($row->document_type ?? ''),
                    'legalDocumentRef' => (string) ($row->legal_document_ref ?? ''),
                    'economicRef' => (string) ($row->economic_ref ?? ''),
                ],
                max(1, ((int) ($row->source_seq ?? 0)) + 1),
            );
        }
    }

    /**
     * M4b.2: Atomically promote a pre-issuance legal-document projection to `issued` ONLY WHEN:
     * - seller_ref, legal_document_ref, economic_ref, billing_account_ref, and document_type match;
     * - existing status is mutable pre-issuance (`draft` or `rendered`);
     * - authoritative issuance sequence is strictly newer (`source_seq < $issuedSeq`).
     *
     * Preserves all later authoritative terminal states (`voided`, `cancelled`, `superseded`, `failed`)
     * and treats an identical already-issued acknowledgement as idempotent.
     */
    private function markDocumentProjectionIssued(
        string $sellerRef,
        string $legalDocumentRef,
        string $economicRef,
        string $billingAccountRef,
        string $documentType,
        int $issuedSeq,
    ): bool {
        $db = $this->dbOrNull();
        if ($db === null) {
            return false;
        }
        if ($legalDocumentRef === ''
            || $economicRef === ''
            || $billingAccountRef === ''
            || $documentType === ''
            || $issuedSeq < 1
        ) {
            return false;
        }

        $table = self::isSqlite($db) ? 'bil_document_projections' : 'commerce.bil_document_projections';
        if (! self::hasProjectionTable($db, $table, 'bil_document_projections')) {
            return false;
        }

        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
        $affected = $db->affectingStatement(
            "UPDATE {$table} SET status = 'issued', source_seq = ?, updated_at = ? "
            .'WHERE seller_ref = ? AND legal_document_ref = ? AND economic_ref = ? AND billing_account_ref = ? AND document_type = ? '
            ."AND status IN ('draft', 'rendered') AND source_seq < ?",
            [
                $issuedSeq,
                $now,
                $sellerRef,
                $legalDocumentRef,
                $economicRef,
                $billingAccountRef,
                $documentType,
                $issuedSeq,
            ],
        );
        if ($affected === 1) {
            return true;
        }

        // Idempotent acknowledgement check: if the exact row is already `issued` at >= $issuedSeq, return true;
        // if it has moved to a terminal state (e.g., `voided` at seq 90) or mismatched, preserve it and return false!
        $current = $db->table($table)
            ->where('seller_ref', $sellerRef)
            ->where('legal_document_ref', $legalDocumentRef)
            ->where('economic_ref', $economicRef)
            ->where('billing_account_ref', $billingAccountRef)
            ->where('document_type', $documentType)
            ->first();

        return $current !== null
            && (string) ($current->status ?? '') === 'issued'
            && (int) ($current->source_seq ?? 0) >= $issuedSeq;
    }

    /**
     * M6: Compute conservative server-relative deadline from pre-request lease timestamp.
     *
     * @param  array<string, mixed>  $task
     */
    private function computeTaskDeadline(array $task, float $leasedAt, int $leaseTtlSeconds): float
    {
        $conservativeLocal = $leasedAt + max(1.0, (float) $leaseTtlSeconds - self::LEASE_CLOCK_SKEW_SECONDS);
        $rawExpires = $task['lease_expires_at'] ?? null;
        if (is_numeric($rawExpires)) {
            return min($conservativeLocal, (float) $rawExpires);
        }
        if (is_string($rawExpires) && $rawExpires !== '') {
            try {
                $ts = (float) (new DateTimeImmutable($rawExpires))->format('U.u');

                return min($conservativeLocal, $ts);
            } catch (Throwable) {
                return $conservativeLocal;
            }
        }

        return $conservativeLocal;
    }

    private function requiredLeaseSecondsForKind(string $kind, int $leaseTtlSeconds): float
    {
        $configured = (float) $this->config->spiLeaseRenewMarginSeconds;
        $boundedOp = match ($kind) {
            'dispatch_payment', 'render_document', 'fiscalize' => self::MIN_OPERATION_LEASE_SECONDS,
            default => $configured,
        };

        // M5: Never silently shrink the required operation budget below MIN_OPERATION_LEASE_SECONDS
        // when a short lease TTL (e.g. 5s) cannot cover the bounded 15s+ external request.
        return max($configured, $boundedOp);
    }

    /**
     * M5: Ensure lease is unexpired and has at least `$minRemainingSeconds`; proactively heartbeat
     * and compute the renewed deadline conservatively from the PRE-REQUEST timestamp (never post-response).
     * Rejects renewed leases whose remaining duration still cannot cover `$minRemainingSeconds`!
     *
     * @return array{status: string, lease_token: string, deadline: float, problem_code?: ?string}
     */
    private function ensureLeaseValid(
        string $sellerRef,
        string $taskId,
        string $leaseToken,
        int $currentEpoch,
        float $deadline,
        int $leaseTtlSeconds,
        float $minRemainingSeconds,
    ): array {
        $now = $this->nowSeconds();
        $remaining = $deadline - $now;

        if ($remaining <= 0.0) {
            return [
                'status' => 'lease_expired',
                'lease_token' => $leaseToken,
                'deadline' => $deadline,
            ];
        }

        if ($remaining < $minRemainingSeconds) {
            // M5: Record timestamp BEFORE sending heartbeat so server-side expiry is never overestimated!
            $hbStartedAt = $now;
            try {
                $hb = $this->heartbeat($sellerRef, $taskId, $leaseToken, $currentEpoch);
                $newToken = is_string($hb['lease_token'] ?? null) && $hb['lease_token'] !== ''
                    ? $hb['lease_token']
                    : $leaseToken;
                $newDeadline = $this->computeTaskDeadline($hb, $hbStartedAt, $leaseTtlSeconds);
                $renewedRemaining = $newDeadline - $this->nowSeconds();
                if ($renewedRemaining <= 0.0 || $renewedRemaining < $minRemainingSeconds) {
                    return [
                        'status' => 'lease_expired',
                        'lease_token' => $newToken,
                        'deadline' => $newDeadline,
                    ];
                }

                return [
                    'status' => 'valid',
                    'lease_token' => $newToken,
                    'deadline' => $newDeadline,
                ];
            } catch (ProblemException $e) {
                if ($this->isStaleEpochProblem($e)) {
                    return [
                        'status' => 'parked_stale_epoch',
                        'lease_token' => $leaseToken,
                        'deadline' => $deadline,
                        'problem_code' => $e->problemCode,
                    ];
                }

                return [
                    'status' => 'lease_lost',
                    'lease_token' => $leaseToken,
                    'deadline' => $deadline,
                    'problem_code' => $e->problemCode,
                ];
            }
        }

        return [
            'status' => 'valid',
            'lease_token' => $leaseToken,
            'deadline' => $deadline,
        ];
    }

    /** @param array<string, mixed> $party */
    private static function formatPartySnapshot(array $party): string
    {
        $fields = [
            'legalName' => 'Наименование', 'taxId' => 'ИНН', 'kpp' => 'КПП', 'legalAddress' => 'Адрес',
            'bankName' => 'Банк', 'bik' => 'БИК', 'accountNumber' => 'Расчётный счёт', 'corrAccount' => 'Корреспондентский счёт',
            'treasuryAccount' => 'Казначейский счёт', 'eksAccountNumber' => 'ЕКС', 'treasuryPersonalAccount' => 'Л/С',
            'kbk' => 'КБК', 'oktmo' => 'ОКТМО', 'ikz' => 'ИКЗ', 'contractNumber' => 'Контракт', 'contractDate' => 'Дата контракта',
        ];
        $aliases = ['accountNumber' => 'bankAccount', 'eksAccountNumber' => 'eks'];
        $lines = [];
        foreach ($fields as $key => $caption) {
            $value = $party[$key] ?? $party[$aliases[$key] ?? $key] ?? null;
            if (is_string($value) && $value !== '') {
                $lines[] = $caption.' '.$value;
            }
        }

        return implode("\n", $lines);
    }

    private static function formatRussianMoney(int $minor): string
    {
        return ($minor < 0 ? '-' : '').sprintf('%d,%02d', abs(intdiv($minor, 100)), abs($minor % 100));
    }

    /** @return list<list<bool>>|null */
    private static function buildPaymentQr(RenderDocumentInput $input): ?array
    {
        $seller = $input->sellerSnapshot;
        $fields = [
            'Name' => $seller['legalName'] ?? null,
            'PersonalAcc' => $seller['treasuryAccount'] ?? $seller['accountNumber'] ?? $seller['bankAccount'] ?? null,
            'BankName' => $seller['bankName'] ?? null,
            'BIC' => $seller['bik'] ?? null,
            'CorrespAcc' => $seller['eksAccountNumber'] ?? $seller['eks'] ?? $seller['corrAccount'] ?? null,
            'PayeeINN' => $seller['taxId'] ?? null,
            'KPP' => $seller['kpp'] ?? null,
            'Sum' => (string) $input->totalMinor,
            'Purpose' => 'Оплата по счёту '.$input->legalNumber,
            'CBC' => $seller['kbk'] ?? $input->termsSnapshot['kbk'] ?? null,
            'OKTMO' => $seller['oktmo'] ?? null,
            'PersAcc' => $seller['treasuryPersonalAccount'] ?? null,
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

    private function nowSeconds(): float
    {
        return $this->clock !== null ? ($this->clock)() : microtime(true);
    }

    private function vaultEnvironment(): string
    {
        return in_array($this->config->environment, ['live', 'production'], true) ? 'live' : 'test';
    }

    private function filesActorCredential(): string
    {
        $cred = $this->config->filesActorCredential;
        if ($cred === null || trim($cred) === '') {
            $envCred = getenv('COMMERCE_FILES_ACTOR_CREDENTIAL');
            $cred = is_string($envCred) && trim($envCred) !== '' ? $envCred : null;
        }
        if ($cred === null) {
            throw new DomainException('Files audience actor credential (COMMERCE_FILES_ACTOR_CREDENTIAL) is required.');
        }

        return $cred;
    }

    /**
     * M2: Resolve Files document custody scope (`school` or `ministry` UUID).
     * Mirrors `DocumentRenderBindingStore::vaultScope()`: central B2B invoices with a valid
     * `school_scope_id` default their scopeType to `school` when `scopeType` was not explicitly set.
     *
     * @param  array<string, mixed>  $terms
     * @return array{0: string, 1: string}
     */
    private static function resolveVaultScope(string $sellerRef, array $terms): array
    {
        $parts = explode(':', $sellerRef, 3);
        $type = $terms['scopeType'] ?? $terms['scope_type'] ?? (isset($terms['school_scope_id']) ? 'school' : null);
        $id = $terms['scopeId'] ?? $terms['scope_id'] ?? $terms['school_scope_id'] ?? null;
        if (isset($parts[2]) && in_array($parts[1], ['school', 'ministry'], true)) {
            $type = $parts[1];
            $id = $parts[2];
        }
        if (! is_string($type) || ! in_array($type, ['school', 'ministry'], true) || ! is_string($id) || ! Str::isUuid($id)) {
            throw new DomainException('Valid tenant UUID scope (school or ministry) is required for Files document custody.');
        }

        return [$type, strtolower($id)];
    }

    private static function normalizeFilesOwnerRef(string $billingAccountRef, string $scopeType, string $scopeId): string
    {
        if (preg_match('/\A(billing_account|school_crm|school|ministry):([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\z/i', $billingAccountRef, $m) === 1) {
            return strtolower($m[1]).':'.strtolower($m[2]);
        }
        if (str_starts_with($billingAccountRef, 'acct:school:')) {
            $candidate = substr($billingAccountRef, strlen('acct:school:'));
            if (Str::isUuid($candidate)) {
                return 'billing_account:'.strtolower($candidate);
            }
        }
        if (Str::isUuid($billingAccountRef)) {
            return 'billing_account:'.strtolower($billingAccountRef);
        }

        return $scopeType.':'.$scopeId;
    }

    private static function sanitizeFilename(string $filename): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $filename) ?? $filename;

        return substr(trim($clean, '-'), 0, 180) ?: 'document.pdf';
    }

    private static function formatMinorAmount(int $minor): string
    {
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }

    private function dbOrNull(): ?ConnectionInterface
    {
        if ($this->db !== null) {
            return $this->db;
        }
        try {
            if (function_exists('app') && app()->bound('db')) {
                return DB::connection($this->config->connection);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function acquisitionsTable(ConnectionInterface $db): string
    {
        return self::isSqlite($db) ? 'bil_acquisitions' : 'commerce.bil_acquisitions';
    }

    private static function hasProjectionTable(ConnectionInterface $db, string $table, string $plain): bool
    {
        if (! method_exists($db, 'getSchemaBuilder')) {
            return false;
        }
        $schema = $db->getSchemaBuilder();

        return $schema->hasTable($table) || ($plain !== $table && $schema->hasTable($plain));
    }

    private static function isSqlite(ConnectionInterface $db): bool
    {
        return method_exists($db, 'getDriverName') && $db->getDriverName() === 'sqlite';
    }

    private function hostConfigValue(string $key, mixed $default): mixed
    {
        if (function_exists('app') && app()->bound('config')) {
            return app('config')->get($key, $default);
        }

        return $default;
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

    /**
     * M5: Build an actual `AtolFiscalDriver` backed by durable local `commerce.bil_acquisitions`
     * execution and frozen legal-document snapshots (with optional fallback to legacy stores),
     * so Rust-only payments can execute real ATOL fiscal registration and receipt recovery
     * without requiring legacy PHP `billium_execution_*` or `billium_document_legal` rows.
     */
    public static function createRustFiscalDriver(
        EdufyDispatchEgress $egress,
        EdufyMerchantCredentials $credentials,
        EdufyBilliumRustConfig $config,
        ?ConnectionInterface $db = null,
        ?ExecutionStore $legacyStore = null,
        ?LegalDocumentQueries $legacyDocuments = null,
        string $callbackKey = '',
    ): AtolFiscalDriver {
        $resolveDb = static function () use ($db, $config): ConnectionInterface {
            return $db ?? DB::connection($config->connection);
        };

        $documents = new readonly class($resolveDb, $config, $legacyDocuments) implements LegalDocumentQueries
        {
            /** @param Closure(): ConnectionInterface $resolveDb */
            public function __construct(
                private Closure $resolveDb,
                private EdufyBilliumRustConfig $config,
                private ?LegalDocumentQueries $legacy,
            ) {}

            public function find(DocumentScope $scope, string $legalDocumentRef): ?LegalDocumentView
            {
                if ($this->legacy !== null) {
                    $existing = $this->legacy->find($scope, $legalDocumentRef);
                    if ($existing !== null) {
                        return $existing;
                    }
                }

                $db = ($this->resolveDb)();
                $isSqlite = method_exists($db, 'getDriverName') && $db->getDriverName() === 'sqlite';
                $docProjTable = $isSqlite ? 'bil_document_projections' : 'commerce.bil_document_projections';

                // M4b: Require durable affirmative issuance evidence (`status = 'issued'`, `source_seq >= 1`)
                // in `bil_document_projections`. Missing, draft, rendered, voided, or unreadable states fail closed!
                try {
                    if (! method_exists($db, 'getSchemaBuilder') || ! $db->getSchemaBuilder()->hasTable($docProjTable)) {
                        return null;
                    }
                    $docProj = $db->table($docProjTable)
                        ->where('seller_ref', $scope->sellerRef)
                        ->where('legal_document_ref', $legalDocumentRef)
                        ->first();
                } catch (Throwable) {
                    return null;
                }

                if ($docProj === null || (string) ($docProj->status ?? '') !== 'issued') {
                    return null;
                }
                $docSeq = (int) ($docProj->source_seq ?? 0);
                $docEconomicRef = is_string($docProj->economic_ref ?? null) ? trim($docProj->economic_ref) : '';
                $docBillingAccountRef = is_string($docProj->billing_account_ref ?? null) ? trim($docProj->billing_account_ref) : '';
                $docCurrency = is_string($docProj->currency ?? null) ? trim($docProj->currency) : '';
                $docTotalMinor = (int) ($docProj->total_minor ?? 0);
                $docType = DocumentType::tryFrom((string) ($docProj->document_type ?? ''));
                if ($docSeq < 1
                    || $docEconomicRef === ''
                    || $docBillingAccountRef === ''
                    || $docCurrency === ''
                    || $docTotalMinor <= 0
                    || $docType === null
                ) {
                    return null;
                }

                $acqTable = $isSqlite ? 'bil_acquisitions' : 'commerce.bil_acquisitions';
                $expectedEpoch = $this->config->authorityEpochFor($scope->sellerRef);
                $rows = $db->table($acqTable)
                    ->where('seller_ref', $scope->sellerRef)
                    ->where('shadow_only', false)
                    ->where('invoice_ref', $docEconomicRef)
                    ->where('authority_epoch', $expectedEpoch)
                    ->get();

                foreach ($rows as $row) {
                    $rowState = (string) ($row->state ?? '');
                    if (in_array($rowState, ['requested', 'failed', 'compensated'], true)) {
                        continue;
                    }
                    if ((int) ($row->min_required_seq ?? 0) < 1) {
                        continue;
                    }

                    $replay = BilliumRustPaymentFacade::decodeReplayPayload($row->replay_payload ?? []);
                    $candidateLegal = (string) ($replay['legal_document_ref'] ?? ('legal:'.($row->payment_ref ?? '')));
                    if ($docType === DocumentType::Invoice && $candidateLegal !== $legalDocumentRef) {
                        continue;
                    }

                    $replayBillingAccount = is_string($replay['billing_account_ref'] ?? null) ? trim($replay['billing_account_ref']) : '';
                    $totalMinor = (int) ($replay['amount_minor'] ?? 0);
                    $taxMinor = (int) ($replay['tax_minor'] ?? 0);
                    $currency = (string) ($replay['currency'] ?? '');
                    if ($replayBillingAccount !== $docBillingAccountRef
                        || $currency !== $docCurrency
                        || $totalMinor !== $docTotalMinor
                    ) {
                        continue;
                    }

                    $approvedDigest = is_string($replay['approved_snapshot_digest'] ?? null) ? trim($replay['approved_snapshot_digest']) : '';
                    $sellerSnapshot = is_array($replay['seller_snapshot'] ?? null) ? $replay['seller_snapshot'] : [];
                    $buyerSnapshot = is_array($replay['buyer_snapshot'] ?? null) ? $replay['buyer_snapshot'] : [];
                    $taxSnapshot = is_array($replay['tax_snapshot'] ?? null) ? $replay['tax_snapshot'] : [];
                    $termsSnapshot = is_array($replay['terms_snapshot'] ?? null) ? $replay['terms_snapshot'] : [];
                    $rawLines = is_array($replay['lines'] ?? null) ? $replay['lines'] : [];

                    if ($approvedDigest === ''
                        || ! is_string($sellerSnapshot['taxId'] ?? null) || trim($sellerSnapshot['taxId']) === ''
                        || ! is_string($buyerSnapshot['email'] ?? null) || trim($buyerSnapshot['email']) === ''
                        || ! is_array($taxSnapshot['lines'] ?? null) || $taxSnapshot['lines'] === []
                        || $rawLines === []
                    ) {
                        continue;
                    }

                    $linesSnapshot = [];
                    foreach ($rawLines as $idx => $line) {
                        if (! is_array($line)) {
                            continue;
                        }
                        $linesSnapshot[] = [
                            'lineRef' => (string) ($line['id'] ?? ('line-'.($idx + 1))),
                            'componentRef' => (string) ($line['component'] ?? 'checkout'),
                            'description' => (string) ($line['name'] ?? ($line['component'] ?? 'Service')),
                            'quantity' => (string) ($line['quantity'] ?? '1'),
                        ];
                    }
                    $issuedAt = (string) ($replay['placed_at'] ?? $row->created_at ?? gmdate('Y-m-d\TH:i:s.u\Z'));

                    return new LegalDocumentView(
                        id: 1,
                        legalDocumentRef: $legalDocumentRef,
                        sellerRef: $scope->sellerRef,
                        environment: $scope->environment,
                        documentType: $docType,
                        economicRef: $docEconomicRef,
                        documentRevision: 1,
                        seriesRef: 'ru_standard_invoice',
                        periodKey: substr($issuedAt, 0, 4),
                        sequenceNumber: $docSeq,
                        legalNumber: (string) ($replay['order_number'] ?? $row->payment_ref),
                        status: LegalDocumentStatus::Issued,
                        profileVersion: 1,
                        finalizationId: 1,
                        basisRevision: 1,
                        basisDigest: (string) ($replay['terms_digest'] ?? hash('sha256', $legalDocumentRef)),
                        approvedSnapshotDigest: $approvedDigest,
                        currency: $currency,
                        subtotalMinor: max(0, $totalMinor - $taxMinor),
                        taxMinor: $taxMinor,
                        totalMinor: $totalMinor,
                        sellerSnapshot: $sellerSnapshot,
                        buyerSnapshot: $buyerSnapshot,
                        taxSnapshot: $taxSnapshot,
                        termsSnapshot: $termsSnapshot,
                        linesSnapshot: $linesSnapshot,
                        displayMetadata: [],
                        originalLegalDocumentRef: null,
                        voidReason: null,
                        voidedAt: null,
                        receiptRef: 'rust:'.(string) $row->acquisition_id,
                        issuedAt: $issuedAt,
                    );
                }

                return null;
            }

            public function findByEconomicRef(DocumentScope $scope, DocumentType $documentType, string $economicRef, int $documentRevision = 1): ?LegalDocumentView
            {
                if ($this->legacy !== null) {
                    $existing = $this->legacy->findByEconomicRef($scope, $documentType, $economicRef, $documentRevision);
                    if ($existing !== null) {
                        return $existing;
                    }
                }

                $db = ($this->resolveDb)();
                $isSqlite = method_exists($db, 'getDriverName') && $db->getDriverName() === 'sqlite';
                $docProjTable = $isSqlite ? 'bil_document_projections' : 'commerce.bil_document_projections';

                try {
                    if (! method_exists($db, 'getSchemaBuilder') || ! $db->getSchemaBuilder()->hasTable($docProjTable)) {
                        return null;
                    }
                    $docProj = $db->table($docProjTable)
                        ->where('seller_ref', $scope->sellerRef)
                        ->where('economic_ref', $economicRef)
                        ->where('document_type', $documentType->value)
                        ->where('status', 'issued')
                        ->first();
                } catch (Throwable) {
                    return null;
                }
                if ($docProj === null || ! is_string($docProj->legal_document_ref ?? null) || trim($docProj->legal_document_ref) === '') {
                    return null;
                }

                return $this->find($scope, trim($docProj->legal_document_ref));
            }

            public function numberJournal(DocumentScope $scope, string $seriesRef, string $periodKey): array
            {
                return $this->legacy !== null ? $this->legacy->numberJournal($scope, $seriesRef, $periodKey) : [];
            }
        };

        $store = new readonly class($resolveDb, $config, $legacyStore) implements ExecutionStore
        {
            /** @param Closure(): ConnectionInterface $resolveDb */
            public function __construct(
                private Closure $resolveDb,
                private EdufyBilliumRustConfig $config,
                private ?ExecutionStore $legacy,
            ) {}

            public function operation(ExecutionScope $executionScope, string $string, ?TransactionContext $context = null): ?OperationRecord
            {
                if ($this->legacy !== null) {
                    $existing = $this->legacy->operation($executionScope, $string, $context);
                    if ($existing !== null) {
                        return $existing;
                    }
                }

                $db = ($this->resolveDb)();
                $isSqlite = method_exists($db, 'getDriverName') && $db->getDriverName() === 'sqlite';
                $table = $isSqlite ? 'bil_acquisitions' : 'commerce.bil_acquisitions';
                $row = $db->table($table)
                    ->where('seller_ref', $executionScope->sellerRef)
                    ->where('payment_ref', $string)
                    ->where('shadow_only', false)
                    ->first();
                if ($row === null) {
                    return null;
                }

                // M4: Require verified execution outcome (`succeeded`), non-empty execution_id,
                // non-empty external_payment_ref, matching authority_epoch, and verified provider evidence!
                // Never construct an execution operation from `invoiced` or unexecuted acquisitions.
                $rowState = (string) ($row->state ?? '');
                if ($rowState !== 'succeeded') {
                    return null;
                }
                if ((int) ($row->authority_epoch ?? 0) !== $this->config->authorityEpochFor($executionScope->sellerRef)) {
                    return null;
                }
                $executionId = is_string($row->execution_id ?? null) ? trim($row->execution_id) : '';
                $externalRef = is_string($row->external_payment_ref ?? null) ? trim($row->external_payment_ref) : '';
                if ($executionId === '' || $externalRef === '') {
                    return null;
                }

                $replay = BilliumRustPaymentFacade::decodeReplayPayload($row->replay_payload ?? []);
                $verifiedDispatch = is_array($replay['verified_dispatch'] ?? null) ? $replay['verified_dispatch'] : null;
                $amountMinor = (int) ($replay['amount_minor'] ?? 0);
                $currency = (string) ($replay['currency'] ?? '');
                if ($verifiedDispatch === null
                    || $amountMinor <= 0
                    || $currency === ''
                    || (string) ($verifiedDispatch['execution_id'] ?? '') !== $executionId
                    || (string) ($verifiedDispatch['external_payment_ref'] ?? '') !== $externalRef
                    || (string) ($verifiedDispatch['provider_status'] ?? '') !== 'succeeded'
                    || (int) ($verifiedDispatch['verified_amount_minor'] ?? 0) !== $amountMinor
                    || (string) ($verifiedDispatch['verified_currency'] ?? '') !== $currency
                ) {
                    return null;
                }

                // M4a: Reconstruct the EXACT FrozenBinding persisted by writer-admitted payment/refund dispatch.
                // Never mix fiscal credentials into the original payment operation identity or fabricate fallbacks!
                $frozen = is_array($verifiedDispatch['frozen_binding'] ?? null) ? $verifiedDispatch['frozen_binding'] : null;
                if ($frozen === null) {
                    return null;
                }

                $requiredFields = [
                    'execution_profile',
                    'business_intent_ref',
                    'root_operation_ref',
                    'merchant_revision_ref',
                    'merchant_account_ref',
                    'driver_id',
                    'driver_contract_version',
                    'capability_digest',
                    'semantic_digest',
                    'canonicalization_version',
                    'source_context',
                ];
                foreach ($requiredFields as $field) {
                    if (! is_string($frozen[$field] ?? null) || trim($frozen[$field]) === '') {
                        return null;
                    }
                }

                $kind = (string) ($row->acquisition_kind ?? '') === BilliumRustPaymentFacade::KIND_REFUND
                    ? EffectKind::Refund
                    : EffectKind::Charge;
                $expectedRootOp = $kind === EffectKind::Refund
                    ? (string) ($replay['original_payment_ref'] ?? $string)
                    : $string;
                if (trim($frozen['root_operation_ref']) !== $expectedRootOp) {
                    return null;
                }

                $collectionAuthRef = is_string($frozen['collection_authorization_ref'] ?? null)
                    && trim($frozen['collection_authorization_ref']) !== ''
                    ? trim($frozen['collection_authorization_ref'])
                    : null;

                $binding = new FrozenBinding(
                    scope: $executionScope,
                    executionProfile: trim($frozen['execution_profile']),
                    businessIntentRef: trim($frozen['business_intent_ref']),
                    rootOperationRef: trim($frozen['root_operation_ref']),
                    merchantRevisionRef: trim($frozen['merchant_revision_ref']),
                    merchantAccountRef: trim($frozen['merchant_account_ref']),
                    driverId: trim($frozen['driver_id']),
                    driverContractVersion: trim($frozen['driver_contract_version']),
                    capabilityDigest: trim($frozen['capability_digest']),
                    semanticDigest: trim($frozen['semantic_digest']),
                    canonicalizationVersion: trim($frozen['canonicalization_version']),
                    collectionAuthorizationRef: $collectionAuthRef,
                    sourceContext: trim($frozen['source_context']),
                );

                return new OperationRecord(
                    id: 1,
                    operationRef: $string,
                    rootOperationRef: $expectedRootOp,
                    kind: $kind,
                    binding: $binding,
                    requested: new Money($amountMinor, Currency::of($currency)),
                    revision: (int) ($row->version ?? 1),
                    state: $rowState,
                    economicDigest: trim($frozen['semantic_digest']),
                    authorizationRef: null,
                    createdAt: new DateTimeImmutable((string) ($replay['placed_at'] ?? $replay['requested_at'] ?? $row->created_at ?? 'now'), new DateTimeZone('UTC')),
                );
            }

            public function plan(ExecutionScope $executionScope, string $operationRef, bool $includeChildren = false, ?TransactionContext $context = null): ExecutionLockPlan
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function lock(TransactionContext $transactionContext, ExecutionLockPlan $executionLockPlan): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function namespace(ExecutionScope $executionScope, ?TransactionContext $context = null): NamespaceRecord
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function lockNamespace(TransactionContext $context, ExecutionScope $scope): NamespaceRecord
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function recordAdmissionConflict(TransactionContext $context, AdmissionConflict $conflict): string
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function cancelAdmitted(TransactionContext $context, OperationRecord $operation, string $attemptRef, string $receiptRef): bool
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function finishDispatchWork(TransactionContext $context, string $attemptRef, int $expectedFence, WorkState $state, ?DateTimeImmutable $dueAt, ?string $errorCode): bool
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function importOriginalIdentity(TransactionContext $ctx, ArchivedExecutionIdentity $identity, bool $verifyOnly = false): ExecutionReceipt
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function insertBinding(TransactionContext $transactionContext, FrozenBinding $frozenBinding): ?OperationRecord
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function claimChildBinding(TransactionContext $context, AdmissionPlan $plan, string $businessIntentRef, ?string $reasonCode = null, ?string $category = null): ?OperationRecord
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function childByIdentity(ExecutionScope $scope, EffectKind $kind, string $sourceContext, string $businessIntentRef, ?TransactionContext $context = null): ?OperationRecord
            {
                return null;
            }

            public function prepareObservationPartition(TransactionContext $context, FrozenBinding $binding, string $lineage): ObservationPartition
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function insertOperation(TransactionContext $transactionContext, AdmissionPlan $admissionPlan): OperationRecord
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function insertAttempt(TransactionContext $transactionContext, OperationRecord $operationRecord, string $attemptRef, string $providerReference): AttemptRecord
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function insertDispatchWork(TransactionContext $transactionContext, AttemptRecord $attemptRecord, string $workRef, string $handlerVersion): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function claimAttempt(TransactionContext $transactionContext, string $attemptRef, string $leaseOwner, DateTimeImmutable $leaseUntil): AttemptRecord
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function startDispatch(TransactionContext $transactionContext, DispatchDecision $dispatchDecision): bool
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function capacity(TransactionContext $transactionContext, string $rootRef): CapacitySnapshot
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function reserveCapacity(TransactionContext $transactionContext, Reservation $reservation, CapacitySnapshot $expected): CapacitySnapshot
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function settleReservation(TransactionContext $transactionContext, string $reservationRef, ReservationState $reservationState, Money $consumed, ?string $releaseEvidenceRef, CapacitySnapshot $next): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function appendEvidence(TransactionContext $transactionContext, ProviderEvidence $providerEvidence): string
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function enqueueProviderWork(TransactionContext $transactionContext, string $evidenceRef, string $workRef, string $handlerVersion, ?string $operationHint = null): string
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function providerWork(string $workRef, ?TransactionContext $context = null): ?ProviderWorkInput
            {
                return null;
            }

            public function attemptForOperation(ExecutionScope $scope, string $operationRef, ?TransactionContext $context = null): ?AttemptRecord
            {
                return null;
            }

            public function reservationForOperation(TransactionContext $context, string $operationRef): ?Reservation
            {
                return null;
            }

            public function reservation(TransactionContext $context, string $reservationRef): ?Reservation
            {
                return null;
            }

            public function lastObserved(TransactionContext $context, string $operationRef): ?MaterialSnapshot
            {
                return null;
            }

            public function rootOrderingFrontier(TransactionContext $context, string $rootRef, MaterialSnapshot $incoming): ?MaterialSnapshot
            {
                return null;
            }

            public function latestRootObservation(TransactionContext $context, string $rootRef): ?MaterialSnapshot
            {
                return null;
            }

            public function providerOperationId(ExecutionScope $scope, string $attemptRef): ?string
            {
                return null;
            }

            public function operationByProviderId(ExecutionScope $scope, string $providerId, string $merchantAccountRef, string $providerNamespace, string $providerOperationId): ?OperationRecord
            {
                return null;
            }

            public function bindProviderOperationId(TransactionContext $context, AttemptRecord $attempt, ProviderFact $fact): bool
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function factByIdentity(TransactionContext $context, string $providerIdentityScope, string $factIdentity): ?ProviderFact
            {
                return null;
            }

            public function factForEvidence(TransactionContext $context, string $evidenceRef, string $operationRef): ?ProviderFact
            {
                return null;
            }

            public function applyAttemptFact(TransactionContext $context, AttemptRecord $attempt, ProviderFact $fact, AttemptState $state, ?DateTimeImmutable $lookupDueAt): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function applyCertifiedAbsence(TransactionContext $context, AttemptRecord $attempt, ProviderWorkClaim $claim, VerifiedAbsence $proof, ?CapacitySnapshot $releasedCapacity): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function claimProviderWork(TransactionContext $transactionContext, string $workRef, string $leaseOwner, DateTimeImmutable $until): ?ProviderWorkClaim
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function finishProviderWork(TransactionContext $transactionContext, ProviderWorkClaim $providerWorkClaim, string $state, ?string $resultRef, ?string $errorCode, ?DateTimeImmutable $dueAt): bool
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function appendFact(TransactionContext $transactionContext, ProviderFact $providerFact): bool
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function assertMaterialRevision(TransactionContext $context, MaterialChange $change): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function assertCertifiedDecision(TransactionContext $context, OperationRecord $operation, VerifiedAbsence $proof): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function appendRevision(TransactionContext $transactionContext, MaterialChange $materialChange, string $receiptRef): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function appendDiscrepancy(TransactionContext $transactionContext, string $ref, MaterialChange $materialChange): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function recordQuarantineHold(TransactionContext $context, ProviderWorkClaim $claim, MaterialSnapshot $conflict, string $discrepancyRef, string $reason): ?OperationRecord
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function ensureObservationPartition(TransactionContext $transactionContext, ExecutionScope $executionScope, string $sourceAuthority, string $lineage, string $rootRef): ObservationPartition
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function nextObservationSequence(TransactionContext $transactionContext, int $partitionId): int
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function appendEmission(TransactionContext $transactionContext, ObservationEmission $observationEmission): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function bindEmissionCommandRow(TransactionContext $transactionContext, string $commandRef, int $commandRowId): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function merchantRevision(ExecutionScope $executionScope, string $revisionRef): MerchantRevision
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function appendMerchantRevision(TransactionContext $transactionContext, MerchantRevision $merchantRevision, CapabilitySnapshot $capabilitySnapshot): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function recordRecoveryAction(TransactionContext $transactionContext, RecoveryAction $recoveryAction): ExecutionReceipt
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function authorization(TransactionContext $transactionContext, string $rootOperationRef): ?AuthorizationRecord
            {
                return null;
            }

            public function applyAuthorization(TransactionContext $transactionContext, AuthorizationRecord $authorizationRecord, int $expectedRevision): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function appendReconciliationRun(TransactionContext $transactionContext, ReconciliationRun $reconciliationRun): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function advanceReconciliationRun(TransactionContext $transactionContext, ReconciliationRun $reconciliationRun, string $expectedState): void
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function appendRepairReceipt(TransactionContext $transactionContext, RecoveryAction $recoveryAction, string $beforeDigest, string $afterDigest, array $correctionRefs): ExecutionReceipt
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function transitionNamespace(TransactionContext $transactionContext, ExecutionScope $executionScope, NamespaceState $namespaceState, int $expectedGeneration, string $authorityEvidenceRef): NamespaceRecord
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function finishAttempt(TransactionContext $transactionContext, string $attemptRef, int $expectedFence, AttemptState $attemptState, string $evidenceRef): bool
            {
                throw new LogicException('Read-only Rust fiscal execution store.');
            }

            public function attempt(ExecutionScope $executionScope, string $attemptRef, ?TransactionContext $context = null): ?AttemptRecord
            {
                return null;
            }
        };

        return new AtolFiscalDriver(
            egress: $egress,
            credentials: $credentials,
            policy: new EdufyFiscalPolicySelector($documents),
            store: $store,
            callbackKey: $callbackKey,
        );
    }
}
