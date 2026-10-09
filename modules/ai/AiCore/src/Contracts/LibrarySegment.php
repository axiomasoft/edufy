<?php

declare(strict_types=1);

namespace AiCore\Contracts;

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
