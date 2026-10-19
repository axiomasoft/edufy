<?php

declare(strict_types=1);

namespace Showcase\Application\Pages;

use Showcase\Contracts\ShowcaseWriter;

final readonly class UpsertPage
{
    public function __construct(private ShowcaseWriter $writer) {}

    /** @param array<int, mixed> $blocks */
    public function execute(string $siteId, string $slug, string $title, array $blocks, int $sortOrder = 0): string
    {
        return $this->writer->upsertPage(
            siteId: $siteId,
            slug: $slug,
            title: $title,
            blocks: $blocks,
            sortOrder: $sortOrder,
        );
    }
}
