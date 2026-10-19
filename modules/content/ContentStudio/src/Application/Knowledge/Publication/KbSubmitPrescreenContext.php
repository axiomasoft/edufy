<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

final class KbSubmitPrescreenContext
{
    public ?KbPrescreenOutcome $outcome = null;

    public function remember(KbPrescreenOutcome $outcome): void
    {
        $this->outcome = $outcome;
    }

    public function reset(): void
    {
        $this->outcome = null;
    }
}
