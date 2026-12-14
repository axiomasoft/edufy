<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Infrastructure\Billium\Documents\EdufyDocumentRenderer;
use Billing\Infrastructure\Billium\Fiscal\AtolFiscalDriver;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ProblemException;
use Closure;
use DomainException;
use Edufy\Wire\Client\CallContext;
use LogicException;

/**
 * Dedicated out-of-FPM pull-mode Host SPI worker (Law I1 / S03 §2).
 *
 * Leases `dispatch_payment`, `render_document`, and `fiscalize` tasks from Billium-Rust
 * via `ExecutionTaskClient::leaseHostTasks()`, runs Edufy host drivers at Tx0, and
 * closes tasks via `completeHostTask()`. Never executes inside PHP-FPM.
 */
final readonly class PullHostSpiWorker
{
    /** @var list<string> */
    public const array DEFAULT_KINDS = ['dispatch_payment', 'render_document', 'fiscalize'];

    /** @var list<string> */
    private const array STALE_EPOCH_CODES = ['stale_authority_epoch', 'parked_stale_epoch'];

    /**
     * @param ?Closure(array<string, mixed>, string, array<string, string>): array<string, mixed> $paymentDispatcher
     * @param ?Closure(array<string, mixed>): array<string, mixed> $documentRenderer
     * @param ?Closure(array<string, mixed>): array<string, mixed> $fiscalizer
     */
    public function __construct(
        private ExecutionTaskClient $execution,
        private EdufyBilliumRustConfig $config,
        private ?EdufyDispatchEgress $egress = null,
        private ?EdufyDocumentRenderer $renderer = null,
        private ?HttpDocumentVaultClient $vault = null,
        private ?AtolFiscalDriver $atol = null,
        private ?Closure $paymentDispatcher = null,
        private ?Closure $documentRenderer = null,
        private ?Closure $fiscalizer = null,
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
            'failed' => 0,
            'tasks' => [],
        ];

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
            $outcome = $this->processTask($sellerRef, $currentEpoch, $task);
            $stats['tasks'][] = $outcome;
            match ($outcome['status']) {
                'completed' => $stats['completed']++,
                'blocked_outgoing_disabled' => $stats['blocked_outgoing']++,
                'parked_stale_epoch' => $stats['parked_stale_epoch']++,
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
    private function processTask(string $sellerRef, int $currentEpoch, array $task): array
    {
        $taskId = (string) ($task['task_id'] ?? '');
        $kind = (string) ($task['kind'] ?? '');
        $leaseToken = (string) ($task['lease_token'] ?? '');
        $taskState = (string) ($task['state'] ?? 'leased');
        $taskEpoch = isset($task['authority_epoch']) ? (int) $task['authority_epoch'] : $currentEpoch;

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

        if ($kind === 'dispatch_payment' && !$this->config->outgoingEnabled) {
            return [
                'task_id' => $taskId,
                'kind' => $kind,
                'status' => 'blocked_outgoing_disabled',
                'dispatched' => false,
            ];
        }

        try {
            $result = match ($kind) {
                'dispatch_payment' => $this->handleDispatchPayment($task),
                'render_document' => $this->handleRenderDocument($sellerRef, $task),
                'fiscalize' => $this->handleFiscalize($task),
                default => throw new DomainException("Unsupported Billium-Rust Host SPI task kind '{$kind}'."),
            };
        } catch (DomainException $e) {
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
    private function handleDispatchPayment(array $task): array
    {
        if (!$this->config->outgoingEnabled) {
            throw new LogicException('Real outgoing payment dispatch is forbidden when outgoing_enabled=false.');
        }

        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        $executionId = $payload['execution_id'] ?? null;
        if (!is_string($executionId) || trim($executionId) === '') {
            throw new DomainException('dispatch_payment task payload requires non-empty execution_id.');
        }

        $headers = ['Idempotence-Key' => $executionId];

        if ($this->paymentDispatcher !== null) {
            return ($this->paymentDispatcher)($task, $executionId, $headers);
        }

        if ($this->egress === null) {
            throw new LogicException('EdufyDispatchEgress is required to execute dispatch_payment host tasks.');
        }

        $provider = (string) ($payload['provider'] ?? $this->config->defaultProvider);
        $url = (string) ($payload['endpoint_url'] ?? 'https://api.yookassa.ru/v3/payments');
        $auth = is_array($payload['auth'] ?? null) ? $payload['auth'] : null;
        $options = ['json' => $payload['provider_payload'] ?? $payload];
        if ($auth !== null) {
            $options['auth'] = $auth;
        }

        $response = $this->egress->request('POST', $url, $options, $headers)->throw()->json();

        return [
            'provider' => $provider,
            'execution_id' => $executionId,
            'external_payment_ref' => (string) ($response['id'] ?? $executionId),
            'provider_status' => (string) ($response['status'] ?? 'pending'),
            'confirmation_url' => $response['confirmation']['confirmation_url'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    private function handleRenderDocument(string $sellerRef, array $task): array
    {
        if ($this->documentRenderer !== null) {
            return ($this->documentRenderer)($task);
        }

        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        if ($this->vault === null) {
            throw new LogicException('HttpDocumentVaultClient is required for render_document host tasks.');
        }

        $bytes = is_string($payload['pdf_bytes'] ?? null) ? $payload['pdf_bytes'] : '';
        $sha256 = 'sha256:'.hash('sha256', $bytes);
        $context = new CallContext(
            CallContext::uuid(),
            CallContext::uuid(),
            ['owner' => 'files', 'type' => 'seller', 'id' => $sellerRef, 'purpose' => 'billium.render_document'],
        );
        $stagedId = $this->vault->upload([
            'document_ref' => (string) ($payload['legal_document_ref'] ?? $task['task_id']),
            'content_type' => 'application/pdf',
            'sha256' => $sha256,
        ], $bytes, $context);
        $stored = $this->vault->call('files.documents.store_immutable', [
            'staged_upload_id' => $stagedId,
            'legal_document_ref' => (string) ($payload['legal_document_ref'] ?? $task['task_id']),
            'sha256' => $sha256,
        ], $context);

        return [
            'vaulter_file_ref' => (string) ($stored->data['file_ref'] ?? $stagedId),
            'pdf_sha256' => $sha256,
            'renderer' => $this->renderer !== null ? $this->renderer->rendererName().'@'.$this->renderer->rendererVersion() : EdufyDocumentRenderer::NAME.'@'.EdufyDocumentRenderer::VERSION,
        ];
    }

    /**
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    private function handleFiscalize(array $task): array
    {
        if ($this->fiscalizer !== null) {
            return ($this->fiscalizer)($task);
        }

        if ($this->atol === null) {
            throw new LogicException('AtolFiscalDriver is required for fiscalize host tasks.');
        }

        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];

        return [
            'driver_id' => $this->atol->driverId(),
            'contract_version' => $this->atol->contractVersion(),
            'external_id' => (string) ($payload['external_id'] ?? $task['task_id']),
            'status' => 'queued_atol',
        ];
    }

    private function isStaleEpochProblem(ProblemException $e): bool
    {
        return in_array($e->problemCode, self::STALE_EPOCH_CODES, true)
            || ($e->status === 409 && str_contains($e->problemCode, 'stale_epoch'));
    }

    private static function assertConsoleOnly(): void
    {
        if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            throw new LogicException('PullHostSpiWorker must execute only in a dedicated console worker, never inside PHP-FPM.');
        }
    }
}
