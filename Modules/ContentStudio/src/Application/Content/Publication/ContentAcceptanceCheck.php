<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

final readonly class ContentAcceptanceCheck
{
    public function __construct(private ContentPublicationReport $report) {}

    public function violatingPublishedModuleCount(): int
    {
        return $this->report->violatingPublishedModuleCount();
    }

    public function passes(): bool
    {
        return $this->violatingPublishedModuleCount() === 0;
    }
}
