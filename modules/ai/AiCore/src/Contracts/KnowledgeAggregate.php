<?php

declare(strict_types=1);

namespace AiCore\Contracts;

final readonly class KnowledgeAggregate
{
    public function __construct(
        public string $studentId,
        public int $disciplineCount,
        public int $topicCount,
        public float $averageMastery,
        public int $totalSessions,
        public int $totalErrors,
    ) {}
}
