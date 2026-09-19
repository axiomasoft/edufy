<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

use ContentStudio\Domain\Knowledge\Models\KbEntry;

interface LegalPublicationGate
{
    public function isCleared(KbEntry $entry): LegalPublicationVerdict;
}
