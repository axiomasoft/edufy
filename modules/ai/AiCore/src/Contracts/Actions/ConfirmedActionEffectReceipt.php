<?php

declare(strict_types=1);

namespace AiCore\Contracts\Actions;

final readonly class ConfirmedActionEffectReceipt
{
    /**
     * @param  array<string, mixed>  $ownerEffectPayload
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $actionId,
        public string $taskId,
        public string $operationId,
        public string $ownerContour,
        public string $targetObjectId,
        public string $actorId,
        public string $proposalDigest,
        public string $effectStatus,
        public bool $officialGradeInferred,
        public bool $replayed = false,
        public bool $recoveredFromLostCommit = false,
        public ?string $ownerReceiptRef = null,
        public ?string $reason = null,
        public array $ownerEffectPayload = [],
        public array $metadata = [],
    ) {}
}
