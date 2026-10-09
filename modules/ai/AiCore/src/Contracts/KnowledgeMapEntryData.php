<?php

declare(strict_types=1);

namespace AiCore\Contracts;

use DateTimeImmutable;

final readonly class KnowledgeMapEntryData
{
    public function __construct(
        public string $id,
        public string $studentId,
        public string $disciplineId,
        public ?string $kbTopicId,
        public float $mastery,
        public ?DateTimeImmutable $lastPracticedAt,
    ) {}
}
