<?php

declare(strict_types=1);

namespace Edufy\Wire\Client;

use Edufy\Wire\Context\WireScope;
use Edufy\Wire\Deadline;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Envelope fields chosen by the consumer. operation_id is created and persisted by the consumer BEFORE the first call and reused for
 * every retry/reconcile of the same intent. actor_credential is opaque and never serialised into logs (see __debugInfo).
 */
final readonly class CallContext
{
    /** @var array{type: string, owner: string, id: ?string, purpose: string} */
    public array $scope;

    public WireScope $scopeDto;

    /** @param WireScope|array{type: string, owner: string, id: ?string, purpose: string} $scope */
    public function __construct(
        public string $operationId,
        public string $correlationId,
        WireScope|array $scope,
        #[SensitiveParameter] public ?string $actorCredential = null,
        public ?string $causationId = null,
        public ?int $expectedRevision = null,
        public ?string $reason = null,
        public ?Deadline $deadline = null,
        public ?string $traceparent = null,
    ) {
        $this->scopeDto = $scope instanceof WireScope ? $scope : WireScope::fromArray($scope);
        $this->scope = $this->scopeDto->toArray();
        foreach ([$operationId, $correlationId, $causationId] as $id) {
            if ($id !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id) !== 1) {
                throw new InvalidArgumentException('operation/correlation/causation ids must be UUIDs');
            }
        }
    }

    public function withOperationId(string $operationId): self
    {
        return new self($operationId, $this->correlationId, $this->scope, $this->actorCredential, $this->causationId,
            $this->expectedRevision, $this->reason, $this->deadline, $this->traceparent);
    }

    public function childTraceparent(): string
    {
        $parent = $this->traceparent;
        $traceId = str_replace('-', '', strtolower($this->correlationId));
        $flags = '01';
        if ($parent !== null && preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/D', $parent, $parts) === 1
            && $parts[1] !== str_repeat('0', 32) && $parts[2] !== str_repeat('0', 16)) {
            $traceId = $parts[1];
            $flags = $parts[3];
        }
        if ($traceId === str_repeat('0', 32)) {
            $traceId = str_replace('-', '', self::uuid());
        }
        do {
            $spanId = bin2hex(random_bytes(8));
        } while ($spanId === str_repeat('0', 16) || $spanId === ($parts[2] ?? null));

        return "00-{$traceId}-{$spanId}-{$flags}";
    }

    /** @return array<string, mixed> */
    public function envelope(array $payload, bool $command): array
    {
        $e = ['operation_id' => $this->operationId, 'correlation_id' => $this->correlationId, 'causation_id' => $this->causationId,
            'actor_credential' => $this->actorCredential, 'scope' => $this->scope, 'reason' => $this->reason, 'payload' => (object) $payload];
        if ($command) {
            $e['expected_revision'] = $this->expectedRevision;
        }

        return $e;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['operationId' => $this->operationId, 'correlationId' => $this->correlationId, 'scope' => $this->scope, 'actorCredential' => $this->actorCredential === null ? null : '[redacted]'];
    }

    public static function uuid(): string
    {
        $h = bin2hex(random_bytes(16));
        $h[12] = '4';
        $h[16] = dechex((hexdec($h[16]) & 3) | 8);

        return substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20, 12);
    }
}
