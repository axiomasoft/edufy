<?php

declare(strict_types=1);

namespace ContentStudio\Contracts\KnowKit;

final readonly class KnowKitCorpusReleaseReceipt
{
    /**
     * @param  list<string>  $fragmentIds
     * @param  list<string>  $invalidatedTargets
     * @param  list<string>  $annotatedHistoricalRunIds
     */
    public function __construct(
        public string $releaseId,
        public string $sourceId,
        public int $sourceRevision,
        public int $rightsRevision,
        public string $originalId,
        public string $originalSha256,
        public string $chunkSetId,
        public string $generationId,
        public string $snapshotId,
        public string $status,
        public array $fragmentIds,
        public array $invalidatedTargets = [],
        public array $annotatedHistoricalRunIds = [],
        public ?string $witnessKind = null,
    ) {}
}
