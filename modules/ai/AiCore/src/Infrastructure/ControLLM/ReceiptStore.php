<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ControLLM;

use AiCore\Application\Ports\ControLLM\ReceiptEnvelope;
use AiCore\Application\Ports\ControLLM\ReceiptStorePort;
use AiCore\Application\Ports\ControLLM\VerifiedReceipt;
use ControLlm\Application\Metering\Normalizers\UsageNormalizerRegistry;
use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\UsageReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use RuntimeException;

final readonly class ReceiptStore implements ReceiptStorePort
{
    public function __construct(
        private string $directory,
        private ?ConnectionInterface $connection = null,
    ) {}

    public function put(ReceiptEnvelope $envelope, ModelSpec $spec): VerifiedReceipt
    {
        $this->assertTx0();
        $dir = rtrim($this->directory, '/');
        if ($dir === '') {
            throw new RuntimeException('ReceiptStore directory is not configured.');
        }
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException(sprintf('Unable to create receipt directory "%s".', $dir));
        }

        $payload = json_encode([
            'binding' => $envelope->binding->toArray(),
            'dispatch_key' => $envelope->dispatchKey,
            'purpose' => $envelope->purpose->value,
            'http_status' => $envelope->httpStatus,
            'provider' => $spec->provider,
            'model' => $spec->model,
            'body' => $envelope->rawBody,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $sha256 = hash('sha256', $payload);
        $path = $dir.'/'.$envelope->binding->physicalCallId.'.json';
        $tmp = $path.'.tmp.'.bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $payload, LOCK_EX) === false || ! rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException(sprintf('Unable to write receipt file "%s".', $path));
        }

        $receipt = $this->assess($envelope->httpStatus, $envelope->rawBody, $spec, $envelope->binding, $sha256);

        return new VerifiedReceipt(
            receipt: $receipt,
            pinnedReceiptSha256: $sha256,
            binding: $envelope->binding,
            path: $path,
        );
    }

    public function inspect(
        AttemptBinding|string $bindingOrPath,
        ?string $pinnedSha256 = null,
        ?string $dispatchKey = null,
        ?OperationPurpose $purpose = null,
        ?ModelSpec $spec = null,
    ): VerifiedReceipt|string|null {
        if (is_string($bindingOrPath)) {
            if (! is_file($bindingOrPath)) {
                return null;
            }
            $raw = (string) file_get_contents($bindingOrPath);
            if ($pinnedSha256 !== null && ! hash_equals($pinnedSha256, hash('sha256', $raw))) {
                throw new LogicException('Pinned receipt digest mismatch.');
            }

            return $raw;
        }

        $path = rtrim($this->directory, '/').'/'.$bindingOrPath->physicalCallId.'.json';
        if (! is_file($path)) {
            return null;
        }
        $raw = (string) file_get_contents($path);
        $sha256 = hash('sha256', $raw);
        if ($pinnedSha256 !== null && ! hash_equals($pinnedSha256, $sha256)) {
            return null;
        }
        $stored = json_decode($raw, true);
        if (! is_array($stored)) {
            return null;
        }
        $storedBinding = is_array($stored['binding'] ?? null) ? $stored['binding'] : [];
        if (
            ($storedBinding['physical_call_id'] ?? null) !== $bindingOrPath->physicalCallId
            || ($storedBinding['logical_request_id'] ?? null) !== $bindingOrPath->logicalRequestId
            || ($bindingOrPath->reservationId !== null && ($storedBinding['reservation_id'] ?? null) !== $bindingOrPath->reservationId)
            || ($bindingOrPath->dispatchFence !== null && (int) ($storedBinding['dispatch_fence'] ?? -1) !== $bindingOrPath->dispatchFence)
            || ($dispatchKey !== null && ($stored['dispatch_key'] ?? null) !== $dispatchKey)
        ) {
            return null;
        }

        $effectiveSpec = $spec ?? new ModelSpec((string) ($stored['provider'] ?? ''), (string) ($stored['model'] ?? ''));
        $receipt = $this->assess((int) ($stored['http_status'] ?? 200), (string) ($stored['body'] ?? ''), $effectiveSpec, $bindingOrPath, $sha256);

        return new VerifiedReceipt(
            receipt: $receipt,
            pinnedReceiptSha256: $sha256,
            binding: $bindingOrPath,
            path: $path,
        );
    }

    private function assess(int $httpStatus, string $rawBody, ModelSpec $spec, AttemptBinding $binding, string $evidenceSha256): UsageReceipt
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            return new UsageReceipt(
                provider: $spec->provider,
                model: $spec->model,
                outcome: $httpStatus === 429 ? ReceiptOutcome::NonbillableRetry : ReceiptOutcome::Unknown,
                attemptBinding: $binding,
                evidenceSha256: $evidenceSha256,
                billingMode: $spec->billingMode,
                usageVerified: false,
            );
        }

        $provider = $spec->provider === 'agenthub' ? 'openai' : $spec->provider;
        $normalizerSpec = $provider === $spec->provider
            ? $spec
            : new ModelSpec($provider, $spec->model, $spec->capabilities, $spec->deprecated, $spec->apiVersion, $spec->billingMode);

        return (new UsageNormalizerRegistry)->normalizeReceipt($rawBody, $normalizerSpec, $binding);
    }

    private function assertTx0(): void
    {
        if ($this->connection === null) {
            return;
        }
        if ($this->connection->transactionLevel() !== 0) {
            throw new LogicException('ReceiptStore requires Tx0 (outside database transactions).');
        }
        $pdo = method_exists($this->connection, 'getRawPdo') ? $this->connection->getRawPdo() : null;
        if ($pdo instanceof \PDO && $pdo->inTransaction()) {
            throw new LogicException('ReceiptStore requires Tx0 (PDO is inside a transaction).');
        }
    }
}
