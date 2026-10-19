<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

final class ModulePublicationContext
{
    public PublicationReport $report;

    /** @var array<string, mixed>|null */
    public ?array $manifestPayload = null;

    public ?array $prepared = null;

    public ?array $scope = null;

    public function __construct()
    {
        $this->report = new PublicationReport;
    }

    public function reset(): void
    {
        $this->report = new PublicationReport;
        $this->manifestPayload = null;
        $this->prepared = null;
        $this->scope = null;
    }
}
