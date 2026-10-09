<?php

declare(strict_types=1);

namespace Showcase\Application\Pages;

use Showcase\Contracts\ShowcaseWriter;

final readonly class PublishPage
{
    public function __construct(private ShowcaseWriter $writer) {}

    public function execute(string $pageId, string $actorId): void
    {
        $this->writer->publishPage(pageId: $pageId, actorId: $actorId);
    }
}
