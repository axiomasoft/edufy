<?php

declare(strict_types=1);

namespace AiCore\Contracts\AssistedProcess;

final readonly class AssistedProcessViewReceipt
{
    /**
     * @param  list<string>  $minimizedFields
     * @param  list<string>  $strippedSensitiveFields
     * @param  array<string, mixed>  $proposalPayload
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $processId,
        public string $processKind,
        public string $audience,
        public string $actorId,
        public ?string $studentId,
        public string $operationId,
        public string $factRevision,
        public string $status,
        public bool $confirmable,
        public bool $dataMinimized,
        public array $minimizedFields = [],
        public array $strippedSensitiveFields = [],
        public array $proposalPayload = [],
        public ?string $explanationText = null,
        public ?string $reason = null,
        public bool $replayed = false,
        public array $metadata = [],
    ) {}
}
