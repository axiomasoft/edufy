<?php

declare(strict_types=1);

namespace Showcase\Application\Sites;

use Showcase\Contracts\ShowcaseWriter;

final readonly class PublishSite
{
    public function __construct(private ShowcaseWriter $writer) {}

    public function execute(string $siteId, string $actorId): void
    {
        $this->writer->publishSite(siteId: $siteId, actorId: $actorId);
    }
}
