<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use Edufy\Wire\Context\WireScope;
use Edufy\Wire\Contracts\Operation;
use SensitiveParameter;

/** Validated request handed to the owner's handler. The handler validates the actor and its own object rights. */
final readonly class OperationRequest
{
    /** @var array{type: string, owner: string, id: ?string, purpose: string} */
    public array $scope;

    public WireScope $scopeDto;

    /**
     * @param  WireScope|array{type: string, owner: string, id: ?string, purpose: string}  $scope
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public Operation $operation,
        public CallerIdentity $caller,
        public string $operationId,
        public string $correlationId,
        public ?string $causationId,
        #[SensitiveParameter] public ?string $actorCredential,
        WireScope|array $scope,
        public ?int $expectedRevision,
        public ?string $reason,
        public array $payload,
        public ?InputFingerprint $fingerprint = null,
    ) {
        $this->scopeDto = $scope instanceof WireScope ? $scope : WireScope::fromArray($scope);
        $this->scope = $this->scopeDto->toArray();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['operation' => $this->operation->id, 'caller' => $this->caller->service, 'operationId' => $this->operationId, 'actorCredential' => '[redacted]'];
    }
}
