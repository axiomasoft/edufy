<?php

declare(strict_types=1);

namespace Showcase\Application\Sites;

use Showcase\Contracts\ShowcaseWriter;

final readonly class CreateSite
{
    public function __construct(private ShowcaseWriter $writer) {}

    /** @param array<string, mixed>|null $settings */
    public function execute(string $schoolId, string $slug, string $title, ?array $settings = null): string
    {
        return $this->writer->createSite(
            schoolId: $schoolId,
            slug: $slug,
            title: $title,
            settings: $settings,
        );
    }
}
