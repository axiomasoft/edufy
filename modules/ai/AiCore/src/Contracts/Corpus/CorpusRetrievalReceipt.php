<?php

declare(strict_types=1);

namespace AiCore\Contracts\Corpus;

final readonly class CorpusRetrievalReceipt
{
    /**
     * @param  list<string>  $invalidatedCaches
     * @param  list<string>  $annotatedRunIds
     */
    public function __construct(
        public string $operationId,
        public string $schoolId,
        public string $learnerId,
        public string $sourceId,
        public int $sourceRevision,
        public int $rightsRevision,
        public string $releaseId,
        public string $snapshotId,
        public int $sectionIndex,
        public string $outcome,
        public ?string $passageText,
        public ?string $passageSha256,
        public string $audienceHash,
        public array $invalidatedCaches = [],
        public array $annotatedRunIds = [],
        public ?string $witnessKind = null,
    ) {}
}
