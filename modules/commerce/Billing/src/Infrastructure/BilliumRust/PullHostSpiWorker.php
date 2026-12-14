<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Infrastructure\Billium\Documents\EdufyDocumentRenderer;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Money;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Data\RenderDocumentInput;
use Billium\Documents\Enums\DocumentType;
use Billium\Execution\Contracts\Fiscal\FiscalDriver;
use Billium\Execution\Contracts\MerchantRegistry;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\Fiscal\FiscalDriverResult;
use Billium\Execution\Data\Fiscal\FiscalIntentRecord;
use Billium\Execution\Data\Fiscal\FiscalLookupRequest;
use Billium\Execution\Data\Fiscal\FiscalRegisterRequest;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\MerchantRevisionPolicy;
use Billium\Execution\Data\ResolvedCredentials;
use Billium\Execution\Data\SecretRef;
use Billium\Execution\Enums\Fiscal\FiscalCallbackTrustStrategy;
use Billium\Execution\Enums\Fiscal\FiscalDriverOutcomeState;
use Billium\Execution\Enums\Fiscal\FiscalIntentState;
use Billium\Execution\Enums\Fiscal\FiscalReceiptKind;
use Billium\Execution\Enums\Fiscal\FiscalRoute;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ProblemException;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Edufy\Wire\Client\CallContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Dedicated out-of-FPM pull-mode Host SPI worker (Law I1 / S03 §2).
 *
 * Leases `dispatch_payment`, `render_document`, and `fiscalize` tasks from Billium-Rust
 * via `ExecutionTaskClient::leaseHostTasks()`, enforces lease renewal/expiry guards (M7),
 * runs real Edufy host drivers at Tx0 (B3, M4, M5), persists verified dispatch outcomes
 * back into `commerce.bil_acquisitions` via seller-scoped CAS (M8), and closes tasks via
 * `completeHostTask()`. Never executes inside PHP-FPM and never dispatches shadow tasks (M3).
 */
final readonly class PullHostSpiWorker
{
    /** @var list<string> */
    public const array DEFAULT_KINDS = ['dispatch_payment', 'render_document', 'fiscalize'];

    private const int FILES_INLINE_LIMIT_BYTES = 15_728_640;
    private const int FILES_MAX_BYTES = 524_288_000;
    private const string YOOKASSA_PAYMENTS_URL = 'https://api.yookassa.ru/v3/payments';
    private const string YOOKASSA_REFUNDS_URL = 'https://api.yookassa.ru/v3/refunds';

    /** @var list<string> */
    private const array STALE_EPOCH_CODES = ['stale_authority_epoch', 'parked_stale_epoch'];

    /** @var list<string> */
    private const array LEASE_LOST_CODES = ['lease_expired', 'lease_lost', 'invalid_lease', 'lease_conflict', 'command_conflict'];

    /**
     * @param ?Closure(array<string, mixed>, string, array<string, string>): array<string, mixed> $paymentDispatcher
     * @param ?Closure(array<string, mixed>): array<string, mixed> $documentRenderer
     * @param ?Closure(array<string, mixed>): array<string, mixed> $fiscalizer
     * @param ?Closure(string, string, string, array<string, mixed>): array{shopId: string, secretKey: string, returnUrl?: string, method?: string} $merchantAuthResolver
     * @param ?Closure(string, array<string, mixed>, string): void $dispatchAuthorizer
     * @param ?Closure(string, array<string, mixed>): void $refundFreezeVerifier
     * @param ?Closure(string, string): ?string $originalPaymentLookup
     * @param ?Closure(string, string, array<string, mixed>, int): void $dispatchResultPersister
     * @param ?Closure(string, array<string, mixed>): array{intent: FiscalIntentRecord, merchantRevision: MerchantRevision, credentials: ResolvedCredentials, route: FiscalRoute} $fiscalContextResolver
     * @param ?Closure(): float $clock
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
    ) {}

    /**
     * Poll one batch of Host SPI tasks for a single seller and execute them outside FPM.
     *
     * @param ?list<string> $kinds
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
        if (!is_array($tasks)) {
            return $stats;
        }

        $stats['leased'] = count($tasks);

        foreach ($tasks as $task) {
            if (!is_array($task)) {
                continue;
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
     * @param array<string, mixed> $task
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

        // M3: Enforce explicit Rust authority AND block shadow-originated dispatch tasks even after engine switches.
        if ($kind === 'dispatch_payment') {
            if ($this->isShadowOriginatedTask($sellerRef, $payload)) {
                return [
                    'task_id' => $taskId,
                    'kind' => $kind,
                    'status' => 'blocked_shadow_only',
                    'dispatched' => false,
                ];
            }
            if (!$this->config->canDispatchOutgoingPayments()) {
                return [
                    'task_id' => $taskId,
                    'kind' => $kind,
                    'status' => 'blocked_outgoing_disabled',
                    'dispatched' => false,
                ];
            }
        }

        // M7: Validate lease deadline and renew via heartbeat BEFORE any external side effect.
        $deadline = $this->computeTaskDeadline($task, $leasedAt, $leaseTtlSeconds);
        $leaseCheck = $this->ensureLeaseValid($sellerRef, $taskId, $leaseToken, $currentEpoch, $deadline, $leaseTtlSeconds);
        if ($leaseCheck['status'] !== 'valid') {
            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => $leaseCheck['status'],
                'problem_code' => $leaseCheck['problem_code'] ?? null,
            ];
        }
        $leaseToken = $leaseCheck['lease_token'];
        $deadline = $leaseCheck['deadline'];

        try {
            $result = match ($kind) {
                'dispatch_payment' => $this->handleDispatchPayment($sellerRef, $task),
                'render_document' => $this->handleRenderDocument($sellerRef, $task),
                'fiscalize' => $this->handleFiscalize($sellerRef, $task),
                default => throw new DomainException("Unsupported Billium-Rust Host SPI task kind '{$kind}'."),
            };
        } catch (DomainException|RuntimeException $e) {
            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }

        // Re-verify lease before committing completion; renew if nearing expiry after a slow external call.
        $postCheck = $this->ensureLeaseValid($sellerRef, $taskId, $leaseToken, $currentEpoch, $deadline, $leaseTtlSeconds);
        if ($postCheck['status'] !== 'valid') {
            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => $postCheck['status'],
                'problem_code' => $postCheck['problem_code'] ?? null,
            ];
        }
        $leaseToken = $postCheck['lease_token'];

        try {
            $completion = $this->execution->completeHostTask(
                $sellerRef,
                $taskId,
                $leaseToken,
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
        }

        $completionState = (string) ($completion['state'] ?? $completion['receipt']['state'] ?? 'completed');
        if ($completionState === 'parked_stale_epoch') {
            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => 'parked_stale_epoch',
            ];
        }

        // M8: Persist verified dispatch result (external_payment_ref, confirmation_url, state) into bil_acquisitions.
        if ($kind === 'dispatch_payment') {
            $completionSeq = BilliumRustPaymentFacade::extractJournalSeq($completion);
            $this->persistVerifiedDispatchResult($sellerRef, $payload, $result, $completionSeq);
        }

        return [
            'task_id' => $taskId,
            'kind' => $kind,
            'status' => 'completed',
            'result' => $result,
            'completion' => $completion,
        ];
    }

    /**
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    private function handleDispatchPayment(string $sellerRef, array $task): array
    {
        if (!$this->config->canDispatchOutgoingPayments()) {
            throw new LogicException('Real outgoing payment dispatch is forbidden unless BILLING_ENGINE=rust and outgoing_enabled=true.');
        }

        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        if ($this->isShadowOriginatedTask($sellerRef, $payload)) {
            throw new LogicException('Shadow-originated tasks can never execute real PSP dispatch.');
        }

        $executionId = $payload['execution_id'] ?? null;
        if (!is_string($executionId) || trim($executionId) === '') {
            throw new DomainException('dispatch_payment task payload requires non-empty execution_id.');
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

        $provider = (string) ($payload['provider'] ?? $this->config->defaultProvider);
        if ($provider !== 'yookassa') {
            throw new DomainException("Unsupported Billium-Rust dispatch provider '{$provider}'.");
        }

        $operationKind = (string) ($payload['operation_kind'] ?? 'charge');
        if (!in_array($operationKind, ['charge', 'refund'], true)) {
            throw new DomainException("Unsupported dispatch_payment operation_kind '{$operationKind}'.");
        }

        $amountMinor = isset($payload['amount_minor']) && is_numeric($payload['amount_minor'])
            ? (int) $payload['amount_minor']
            : 0;
        $currency = (string) ($payload['currency'] ?? '');
        if ($amountMinor <= 0 || $currency !== 'RUB') {
            throw new DomainException('YooKassa dispatch requires positive amount_minor in RUB.');
        }

        // Verify dispatch authorization before constructing or sending any PSP request (B3).
        if ($this->dispatchAuthorizer !== null) {
            ($this->dispatchAuthorizer)($sellerRef, $payload, $operationKind);
        }

        // Resolve merchant credentials strictly from local host authority (NEVER from task payload!).
        $auth = $this->resolveMerchantAuth($sellerRef, $provider, $operationKind, $payload);
        $amountValue = self::formatMinorAmount($amountMinor);

        if ($operationKind === 'refund') {
            $refundRef = (string) ($payload['refund_ref'] ?? $payload['operation_ref'] ?? '');
            $originalPaymentRef = (string) ($payload['original_payment_ref'] ?? '');
            if ($refundRef === '' || $originalPaymentRef === '') {
                throw new DomainException('Refund dispatch requires refund_ref and original_payment_ref.');
            }

            // Verify refund freeze locally before dispatching to YooKassa (B3).
            $this->verifyRefundFreezeForDispatch($sellerRef, $payload);

            // Resolve original YooKassa payment_id locally for the same seller (B3).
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

            $method = match ((string) ($auth['method'] ?? $this->config->defaultPaymentMethod)) {
                'card', 'bank_card' => 'bank_card',
                'sbp' => 'sbp',
                default => throw new DomainException('Unsupported YooKassa payment method.'),
            };
            $returnUrl = (string) ($auth['returnUrl'] ?? $this->config->returnUrl);
            if ($returnUrl === '' || !filter_var($returnUrl, FILTER_VALIDATE_URL)) {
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

        $response = $this->egress->request(
            'POST',
            $url,
            [
                'auth' => [$auth['shopId'], $auth['secretKey']],
                'json' => (object) $body,
            ],
            $headers,
        )->throw()->json();

        if (!is_array($response) || !is_string($response['id'] ?? null) || trim($response['id']) === '') {
            throw new DomainException('Provider returned an invalid payment/refund response without id.');
        }

        $confirmationUrl = $operationKind === 'charge'
            && is_string($response['confirmation']['confirmation_url'] ?? null)
            && $response['confirmation']['confirmation_url'] !== ''
            ? $response['confirmation']['confirmation_url']
            : null;

        return [
            'provider' => $provider,
            'operation_kind' => $operationKind,
            'execution_id' => $executionId,
            'external_payment_ref' => $response['id'],
            'provider_status' => (string) ($response['status'] ?? 'pending'),
            'confirmation_url' => $confirmationUrl,
        ];
    }

    /**
     * M4: Build RenderDocumentInput from the actual Rust `render_document` payload
     * (`{receipt, invoice, obligation}`), invoke `DocumentRenderer::render()`, send
     * schema-valid tenant-scoped Files requests, validate the immutable result, and
     * complete ONLY after confirmed storage.
     *
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    private function handleRenderDocument(string $sellerRef, array $task): array
    {
        if ($this->documentRenderer !== null) {
            return ($this->documentRenderer)($task);
        }

        if ($this->renderer === null) {
            throw new LogicException('DocumentRenderer (EdufyDocumentRenderer) is required for render_document host tasks.');
        }
        if ($this->vault === null) {
            throw new LogicException('HttpDocumentVaultClient is required for render_document host tasks.');
        }

        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        [$renderInput, $meta] = $this->buildRenderDocumentInput($sellerRef, $task, $payload);

        $artifact = $this->renderer->render($renderInput);
        $bytes = $artifact->bytes;
        $size = strlen($bytes);
        $expectedHexSha256 = hash('sha256', $bytes);
        $expectedPrefixedDigest = 'sha256:'.$expectedHexSha256;

        if ($artifact->contentType !== 'application/pdf'
            || $size < 1
            || $size > self::FILES_MAX_BYTES
            || !str_starts_with($bytes, '%PDF-')
            || !hash_equals($expectedPrefixedDigest, $artifact->outputDigest)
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

        if ($size <= self::FILES_INLINE_LIMIT_BYTES) {
            $storePayload['content_base64'] = base64_encode($bytes);
        } else {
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
            ], $bytes, $initContext);
            $storePayload['staged_upload_id'] = $stagedId;
        }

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
        if (!is_string($nodeId) || !Str::isUuid($nodeId)
            || !is_string($revisionId) || !Str::isUuid($revisionId)
            || !is_string($blobRef) || $blobRef === ''
            || $storedSha !== $expectedHexSha256
            || (int) $storedSize !== $size
        ) {
            throw new DomainException('Files did not return a verified immutable document storage confirmation.');
        }

        $vaulterFileRef = 'vaulter:'.$nodeId.':'.$revisionId.':'.$blobRef;

        return [
            'vaulter_file_ref' => $vaulterFileRef,
            'pdf_sha256' => $expectedPrefixedDigest,
            'size_bytes' => $size,
            'renderer' => $this->renderer->rendererName().'@'.$this->renderer->rendererVersion(),
            'legalDocument' => [
                'accountRef' => $meta['billing_account_ref'],
                'documentType' => $category,
                'legalDocumentRef' => $renderInput->legalDocumentRef,
                'economicRef' => $meta['invoice_ref'],
            ],
        ];
    }

    /**
     * M5: Invoke real `FiscalDriver::registerReceipt()` (or `findReceipt()` for recovery)
     * and acknowledge completion ONLY on a verified durable outcome.
     *
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    private function handleFiscalize(string $sellerRef, array $task): array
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

        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        $ctx = $this->resolveFiscalContext($sellerRef, $task, $payload);
        $intent = $ctx['intent'];
        $merchantRevision = $ctx['merchantRevision'];
        $credentials = $ctx['credentials'];
        $route = $ctx['route'];
        $externalId = $intent->externalId;
        $providerReceiptId = is_string($payload['provider_receipt_id'] ?? null) && $payload['provider_receipt_id'] !== ''
            ? $payload['provider_receipt_id']
            : $intent->providerReceiptId;

        $outcome = $providerReceiptId !== null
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
            if (!is_string($receiptId) || trim($receiptId) === ''
                || !is_string($outcome->fiscalDocumentNumber) || trim($outcome->fiscalDocumentNumber) === ''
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
            if (!is_string($receiptId) || trim($receiptId) === '') {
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
     * @param array<string, mixed> $task
     * @param array<string, mixed> $payload
     * @return array{0: RenderDocumentInput, 1: array{billing_account_ref: string, invoice_ref: string, reporting_year: int, document_category: string}}
     */
    private function buildRenderDocumentInput(string $sellerRef, array $task, array $payload): array
    {
        $receipt = is_array($payload['receipt'] ?? null) ? $payload['receipt'] : [];
        $invoice = is_array($payload['invoice'] ?? null) ? $payload['invoice'] : [];
        $obligation = is_array($payload['obligation'] ?? null) ? $payload['obligation'] : [];
        $snapshot = is_array($invoice['snapshot'] ?? null) ? $invoice['snapshot'] : [];

        $invoiceRef = (string) ($receipt['invoiceRef'] ?? $invoice['invoiceRef'] ?? $payload['invoice_ref'] ?? '');
        $legalDocumentRef = (string) ($payload['legal_document_ref'] ?? $receipt['legalDocumentRef'] ?? ($invoiceRef !== '' ? 'legal:'.$invoiceRef : ''));
        $legalNumber = (string) ($receipt['invoiceNo'] ?? $payload['legal_number'] ?? '');
        $billingAccountRef = (string) ($invoice['billingAccountRef'] ?? $obligation['billingAccountRef'] ?? $snapshot['billingAccountRef'] ?? '');

        if ($invoiceRef === '' || $legalDocumentRef === '' || $legalNumber === '' || $billingAccountRef === '') {
            throw new DomainException('render_document task payload is missing required receipt/invoice/obligation fields.');
        }

        $currency = (string) ($obligation['money']['currency'] ?? $payload['currency'] ?? 'RUB');
        $totalMinor = isset($obligation['money']['minor']) && is_numeric($obligation['money']['minor'])
            ? (int) $obligation['money']['minor']
            : 0;
        if ($totalMinor <= 0) {
            throw new DomainException('render_document task requires positive obligation.money.minor.');
        }

        $invoiceLines = is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [];
        $taxMinor = 0;
        foreach ($invoiceLines as $line) {
            if (is_array($line) && isset($line['taxMinor']) && is_numeric($line['taxMinor'])) {
                $taxMinor += (int) $line['taxMinor'];
            }
        }
        $subtotalMinor = max(0, $totalMinor - $taxMinor);

        $rawOrderLines = is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];
        $linesSnapshot = [];
        foreach ($rawOrderLines as $idx => $line) {
            if (!is_array($line)) {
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

        $category = (string) ($payload['document_type'] ?? $snapshot['documentType'] ?? 'invoice');
        $documentType = DocumentType::tryFrom($category) ?? DocumentType::Invoice;
        $placedAt = is_string($snapshot['placedAt'] ?? null) && $snapshot['placedAt'] !== ''
            ? new DateTimeImmutable($snapshot['placedAt'])
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $reportingYear = (int) $placedAt->format('Y');

        $approvedDigest = is_string($payload['approved_snapshot_digest'] ?? null) && $payload['approved_snapshot_digest'] !== ''
            ? $payload['approved_snapshot_digest']
            : 'sha256:'.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $sellerSnapshot = is_array($snapshot['sellerSnapshot'] ?? null) ? $snapshot['sellerSnapshot'] : [];
        $buyerSnapshot = is_array($snapshot['buyerSnapshot'] ?? null) ? $snapshot['buyerSnapshot'] : [];
        $taxSnapshot = is_array($snapshot['taxSnapshot'] ?? null) ? $snapshot['taxSnapshot'] : [];
        $termsSnapshot = is_array($snapshot['termsSnapshot'] ?? null)
            ? $snapshot['termsSnapshot']
            : [
                'billingAccountRef' => $billingAccountRef,
                'reportingPeriodEnd' => $placedAt->format('Y-m-d'),
            ];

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
            ],
        ];
    }

    /**
     * @param array<string, mixed> $task
     * @param array<string, mixed> $payload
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
        $rootOperationRef = (string) ($payload['root_operation_ref'] ?? $operationRef);
        $amountMinor = isset($payload['amount_minor']) && is_numeric($payload['amount_minor']) ? (int) $payload['amount_minor'] : 0;
        $currency = (string) ($payload['currency'] ?? 'RUB');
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
        $revisionRef = (string) ($payload['merchant_revision_ref']
            ?? $this->hostConfigValue('edufy-billing-host.execution.fiscal_merchant_revision', '')
            ?? $this->hostConfigValue('edufy-billing-host.execution.checkout_merchant_revision', ''));
        if ($revisionRef === '') {
            throw new DomainException('Merchant revision reference is required for fiscalization.');
        }

        $merchantRevision = $this->merchants->forAdmission($scope, $revisionRef);
        $receiptKind = FiscalReceiptKind::tryFrom((string) ($payload['receipt_kind'] ?? 'sale')) ?? FiscalReceiptKind::Sale;
        $purpose = in_array($receiptKind, [FiscalReceiptKind::Refund, FiscalReceiptKind::CorrectionRefund], true)
            ? 'refund'
            : (isset($payload['provider_receipt_id']) ? 'lookup' : 'new');
        $credentials = $this->credentials->resolve($merchantRevision, $purpose);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $payloadSnapshot = is_array($payload['payload_snapshot'] ?? null) ? $payload['payload_snapshot'] : $payload;
        $payloadDigest = hash('sha256', json_encode($payloadSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $intent = new FiscalIntentRecord(
            id: (int) ($payload['intent_id'] ?? 1),
            intentRef: (string) ($payload['intent_ref'] ?? 'fiscal:'.$externalId),
            scope: $scope,
            executionProfile: (string) ($payload['execution_profile'] ?? 'checkout'),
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
            providerReceiptId: is_string($payload['provider_receipt_id'] ?? null) ? $payload['provider_receipt_id'] : null,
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
     * @param array<string, mixed> $payload
     * @return array{shopId: string, secretKey: string, returnUrl?: string, method?: string}
     */
    private function resolveMerchantAuth(string $sellerRef, string $provider, string $operationKind, array $payload): array
    {
        if ($this->merchantAuthResolver !== null) {
            $auth = ($this->merchantAuthResolver)($sellerRef, $provider, $operationKind, $payload);
        } elseif ($this->credentials !== null && $this->merchants !== null) {
            $namespace = (string) $this->hostConfigValue('edufy-billing-host.execution.callback_namespace', 'checkout');
            $revisionRef = (string) ($payload['merchant_revision_ref']
                ?? $this->hostConfigValue('edufy-billing-host.execution.checkout_merchant_revision', ''));
            if ($revisionRef === '') {
                throw new DomainException('Missing checkout_merchant_revision for local merchant credential resolution.');
            }
            $scope = new ExecutionScope($this->config->installationRef, $sellerRef, $this->vaultEnvironment(), $namespace);
            $revision = $this->merchants->forAdmission($scope, $revisionRef);
            $purpose = $operationKind === 'refund' ? 'refund' : 'new';
            $resolved = $this->credentials->resolve($revision, $purpose);
            $auth = $this->credentials->material($resolved, $revision->merchantAccountRef, $purpose);
        } else {
            throw new DomainException('Local merchant credential resolver is required for YooKassa dispatch.');
        }

        if (!is_string($auth['shopId'] ?? null) || trim($auth['shopId']) === ''
            || !is_string($auth['secretKey'] ?? null) || trim($auth['secretKey']) === ''
        ) {
            throw new DomainException('Resolved merchant credentials must include non-empty shopId and secretKey.');
        }

        return $auth;
    }

    /** @param array<string, mixed> $payload */
    private function verifyRefundFreezeForDispatch(string $sellerRef, array $payload): void
    {
        if ($this->refundFreezeVerifier !== null) {
            ($this->refundFreezeVerifier)($sellerRef, $payload);

            return;
        }

        $refundRef = (string) ($payload['refund_ref'] ?? '');
        $db = $this->dbOrNull();
        if ($db === null) {
            throw new DomainException('Refund freeze verifier or DB connection is required before dispatching a refund.');
        }

        $freeze = $db->table('trf_grant_freezes')
            ->where('state', 'frozen')
            ->where('reason', 'checkout_refund')
            ->where(static function ($q) use ($refundRef): void {
                $q->where('evidence_ref', 'edufy:refund:'.$refundRef)
                    ->orWhere('evidence_ref', 'like', '%:refund:'.$refundRef);
            })
            ->first();
        if ($freeze === null) {
            throw new DomainException('Active refund freeze not found before PSP refund dispatch.');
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

    /** @param array<string, mixed> $payload */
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
        $acqId = is_string($payload['acquisition_id'] ?? null) ? $payload['acquisition_id'] : null;
        $opRef = is_string($payload['operation_ref'] ?? $payload['refund_ref'] ?? null)
            ? (string) ($payload['operation_ref'] ?? $payload['refund_ref'])
            : null;

        try {
            $query = $db->table($table)->where('seller_ref', $sellerRef);
            if ($acqId !== null && $acqId !== '') {
                $query->where('acquisition_id', $acqId);
            } elseif ($opRef !== null && $opRef !== '') {
                $query->where('payment_ref', $opRef);
            } else {
                return false;
            }
            $row = $query->first();

            return $row !== null && (bool) ($row->shadow_only ?? false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * M8: Persist verified dispatch result (`external_payment_ref`, `confirmation_url`, state)
     * into `commerce.bil_acquisitions` using seller-scoped CAS.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $result
     */
    private function persistVerifiedDispatchResult(string $sellerRef, array $payload, array $result, int $completionSeq): void
    {
        $acquisitionId = is_string($payload['acquisition_id'] ?? null) ? $payload['acquisition_id'] : '';
        if ($this->dispatchResultPersister !== null) {
            ($this->dispatchResultPersister)($sellerRef, $acquisitionId, $result, $completionSeq);

            return;
        }

        $db = $this->dbOrNull();
        if ($db === null) {
            return;
        }

        $table = $this->acquisitionsTable($db);
        $opRef = (string) ($payload['operation_ref'] ?? $payload['refund_ref'] ?? '');
        if ($acquisitionId === '' && $opRef === '') {
            return;
        }

        $query = $db->table($table)->where('seller_ref', $sellerRef);
        if ($acquisitionId !== '') {
            $query->where('acquisition_id', $acquisitionId);
        } else {
            $query->where('payment_ref', $opRef);
        }
        $row = $query->first();
        if ($row === null) {
            return;
        }

        $providerStatus = (string) ($result['provider_status'] ?? 'pending');
        $targetState = match ($providerStatus) {
            'succeeded', 'captured' => 'succeeded',
            'canceled', 'cancelled', 'failed', 'failed-terminal' => 'failed',
            default => 'dispatched',
        };
        $allowedFrom = BilliumRustPaymentFacade::ALLOWED_TRANSITIONS[$targetState] ?? ['admitted', 'dispatched'];
        $maxFn = $this->isSqlite($db) ? 'MAX' : 'GREATEST';
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');

        $setClauses = [
            'state = ?',
            "min_required_seq = {$maxFn}(min_required_seq, ?)",
            'version = version + 1',
            'updated_at = ?',
        ];
        $bindings = [$targetState, max(0, $completionSeq), $now];

        if (is_string($result['external_payment_ref'] ?? null) && $result['external_payment_ref'] !== '') {
            $setClauses[] = 'external_payment_ref = ?';
            $bindings[] = $result['external_payment_ref'];
        }
        if (is_string($result['confirmation_url'] ?? null) && $result['confirmation_url'] !== '') {
            $setClauses[] = 'confirmation_url = ?';
            $bindings[] = $result['confirmation_url'];
        }

        $placeholders = implode(', ', array_fill(0, count($allowedFrom), '?'));
        $sql = sprintf(
            'UPDATE %s SET %s WHERE acquisition_id = ? AND seller_ref = ? AND version = ? AND state IN (%s)',
            $table,
            implode(', ', $setClauses),
            $placeholders,
        );
        $bindings = array_merge($bindings, [(string) $row->acquisition_id, $sellerRef, (int) $row->version], $allowedFrom);
        $db->affectingStatement($sql, $bindings);
    }

    /**
     * M7: Compute lease deadline from task metadata and lease acquisition timestamp.
     *
     * @param array<string, mixed> $task
     */
    private function computeTaskDeadline(array $task, float $leasedAt, int $leaseTtlSeconds): float
    {
        $localDeadline = $leasedAt + (float) $leaseTtlSeconds;
        $rawExpires = $task['lease_expires_at'] ?? null;
        if (is_numeric($rawExpires)) {
            return min($localDeadline, (float) $rawExpires);
        }
        if (is_string($rawExpires) && $rawExpires !== '') {
            try {
                $ts = (float) (new DateTimeImmutable($rawExpires))->format('U.u');

                return min($localDeadline, $ts);
            } catch (\Throwable) {
                return $localDeadline;
            }
        }

        return $localDeadline;
    }

    /**
     * M7: Ensure lease is unexpired; proactively heartbeat when remaining TTL drops below renew margin.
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

        $renewMargin = min((float) $this->config->spiLeaseRenewMarginSeconds, $leaseTtlSeconds * 0.5);
        if ($remaining <= $renewMargin) {
            try {
                $hb = $this->heartbeat($sellerRef, $taskId, $leaseToken, $currentEpoch);
                $newToken = is_string($hb['lease_token'] ?? null) && $hb['lease_token'] !== ''
                    ? $hb['lease_token']
                    : $leaseToken;
                $newDeadline = $this->nowSeconds() + (float) $leaseTtlSeconds;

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
     * @param array<string, mixed> $terms
     * @return array{0: string, 1: string}
     */
    private static function resolveVaultScope(string $sellerRef, array $terms): array
    {
        $parts = explode(':', $sellerRef, 3);
        $type = $terms['scopeType'] ?? $terms['scope_type'] ?? null;
        $id = $terms['scopeId'] ?? $terms['scope_id'] ?? $terms['school_scope_id'] ?? null;
        if (isset($parts[2]) && in_array($parts[1], ['school', 'ministry'], true)) {
            $type = $parts[1];
            $id = $parts[2];
        }
        if (!is_string($type) || !in_array($type, ['school', 'ministry'], true) || !is_string($id) || !Str::isUuid($id)) {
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
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function acquisitionsTable(ConnectionInterface $db): string
    {
        return $this->isSqlite($db) ? 'bil_acquisitions' : 'commerce.bil_acquisitions';
    }

    private function isSqlite(ConnectionInterface $db): bool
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
        if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            throw new LogicException('PullHostSpiWorker must execute only in a dedicated console worker, never inside PHP-FPM.');
        }
    }
}
