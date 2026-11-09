<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts\AssistedProcess;

final readonly class SchoolAssistedProcessView
{
    /**
     * @param  list<string>  $minimizedFields
     * @param  list<string>  $strippedFields
     * @param  array<string, mixed>  $ownerFacts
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
        public array $strippedFields = [],
        public array $ownerFacts = [],
        public array $proposalPayload = [],
        public ?string $ownerEffectRef = null,
        public ?string $reason = null,
        public bool $replayed = false,
        public bool $recoveredFromLostCommit = false,
        public array $metadata = [],
    ) {}
}
