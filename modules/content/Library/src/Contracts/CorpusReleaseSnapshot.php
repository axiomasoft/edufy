<?php

declare(strict_types=1);

namespace Library\Contracts;

final readonly class CorpusReleaseSnapshot
{
    /**
     * @param  list<array<string, mixed>>  $fragments
     * @param  list<string>  $invalidatedConsumers
     */
    public function __construct(
        public string $releaseId,
        public string $sourceId,
        public int $sourceRevision,
        public int $rightsRevision,
        public string $originalVersionId,
        public string $originalSha256,
        public string $chunkSetId,
        public string $generationId,
        public string $snapshotId,
        public string $status,
        public array $fragments,
        public array $invalidatedConsumers = [],
        public ?string $witnessKind = null,
    ) {}
}
