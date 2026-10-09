<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

final readonly class KbResolvedEntry
{
    /**
     * @param  array<string, mixed>  $content
     */
    public function __construct(
        public string $entryId,
        public array $content,
        public string $matchedScope,
        public string $mode,
        public bool $matchedByAge,
        public int $applicationOrder,
    ) {}
}
