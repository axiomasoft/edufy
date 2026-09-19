<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

final class KbPublishContext
{
    public ?int $version = null;

    public function reset(): void
    {
        $this->version = null;
    }
}
