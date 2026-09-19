<?php

declare(strict_types=1);

namespace AiCore\Contracts;

final readonly class KnowledgeRunDelta
{
    /** @param array<string, int>|null $errorPatterns */
    public function __construct(
        public string $topic,
        public ?string $subtopic,
        public float $mastery,
        public int $sessionsIncrement = 1,
        public int $errorsIncrement = 0,
        public ?array $errorPatterns = null,
        public ?string $catalogTopicKey = null,
    ) {}
}
