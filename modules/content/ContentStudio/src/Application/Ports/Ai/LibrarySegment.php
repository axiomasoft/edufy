<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/LibrarySegment (owner: ai); disposition pending:C4.2 (A2.5). */
final readonly class LibrarySegment
{
    public function __construct(
        public string $assetId,
        public string $moduleId,
        public string $topicId,
        public string $storageRef,
        public ?int $durationSeconds,
    ) {}
}
