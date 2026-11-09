<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

final class KbPublishContext
{
    public ?int $version = null;

    public ?KbPrescreenOutcome $prescreen = null;

    public ?string $basisId = null;

    public function reset(): void
    {
        $this->version = null;
        $this->prescreen = null;
        $this->basisId = null;
    }
}
