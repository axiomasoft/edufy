<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use Edufy\Wire\Contracts\Operation;
use SensitiveParameter;

/** Validated request handed to the owner's handler. The handler validates the actor and its own object rights. */
final readonly class OperationRequest
{
    /**
     * @param  array{type: string, owner: string, id: ?string, purpose: string}  $scope
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public Operation $operation,
        public CallerIdentity $caller,
        public string $operationId,
        public string $correlationId,
        public ?string $causationId,
        #[SensitiveParameter] public ?string $actorCredential,
        public array $scope,
        public ?int $expectedRevision,
        public ?string $reason,
        public array $payload,
        public ?InputFingerprint $fingerprint = null,
    ) {}

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['operation' => $this->operation->id, 'caller' => $this->caller->service, 'operationId' => $this->operationId, 'actorCredential' => '[redacted]'];
    }
}
