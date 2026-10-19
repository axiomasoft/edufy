<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Legal;

final readonly class CatalogueAcceptanceCheck
{
    public function __construct(private CatalogueLegalReport $report) {}

    public function violatingPublishedEntryCount(): int
    {
        return $this->report->violatingPublishedEntryCount();
    }

    public function passes(): bool
    {
        return $this->violatingPublishedEntryCount() === 0;
    }
}
