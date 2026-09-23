<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

final readonly class KbResolution
{
    /**
     * @param  list<KbResolvedEntry>  $entries
     */
    public function __construct(
        public array $entries,
    ) {}

    /** @return list<array<string, mixed>> */
    public function contents(): array
    {
        return array_map(
            callback: fn (KbResolvedEntry $entry): array => $entry->content,
            array: $this->entries,
        );
    }
}
