<?php

declare(strict_types=1);

namespace Messenger\Contracts;

final readonly class ChatomQualificationDecision
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public bool $allowed,
        public string $check,
        public ?string $reason = null,
        public ?int $revision = null,
        public bool $redacted = false,
        public array $metadata = [],
    ) {}
}
