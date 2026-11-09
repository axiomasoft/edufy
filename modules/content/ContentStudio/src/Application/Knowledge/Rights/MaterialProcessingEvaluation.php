<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Rights;

final readonly class MaterialProcessingEvaluation
{
    public function __construct(
        public bool $allowed,
        public ?string $reason = null,
        public ?string $sourceId = null,
        public ?int $sourceRevision = null,
        public ?string $originalId = null,
        public ?string $rightsRevisionId = null,
        public ?int $rightsRevision = null,
    ) {}

    public static function allow(
        string $sourceId,
        int $sourceRevision,
        string $originalId,
        string $rightsRevisionId,
        int $rightsRevision,
    ): self {
        return new self(
            allowed: true,
            reason: null,
            sourceId: $sourceId,
            sourceRevision: $sourceRevision,
            originalId: $originalId,
            rightsRevisionId: $rightsRevisionId,
            rightsRevision: $rightsRevision,
        );
    }

    public static function deny(string $reason, ?string $sourceId = null): self
    {
        return new self(
            allowed: false,
            reason: $reason,
            sourceId: $sourceId,
        );
    }
}
