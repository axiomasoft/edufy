<?php

declare(strict_types=1);

namespace Edufy\Wire\Client;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Envelope fields chosen by the consumer. operation_id is created and persisted by the consumer BEFORE the first call and reused for
 * every retry/reconcile of the same intent. actor_credential is opaque and never serialised into logs (see __debugInfo).
 */
final readonly class CallContext
{
    /** @param array{type: string, owner: string, id: ?string, purpose: string} $scope */
    public function __construct(
        public string $operationId,
        public string $correlationId,
        public array $scope,
        #[SensitiveParameter] public ?string $actorCredential = null,
        public ?string $causationId = null,
        public ?int $expectedRevision = null,
        public ?string $reason = null,
    ) {
        foreach ([$operationId, $correlationId, $causationId] as $id) {
            if ($id !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id) !== 1) {
                throw new InvalidArgumentException('operation/correlation/causation ids must be UUIDs');
            }
        }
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
