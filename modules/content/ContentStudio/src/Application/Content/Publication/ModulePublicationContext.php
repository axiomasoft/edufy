<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

final class ModulePublicationContext
{
    public PublicationReport $report;

    /** @var array<string, mixed>|null */
    public ?array $manifestPayload = null;

    public function __construct()
    {
        $this->report = new PublicationReport;
    }

    public function reset(): void
    {
        $this->report = new PublicationReport;
        $this->manifestPayload = null;
    }
}
