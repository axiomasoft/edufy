<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

interface LegalPublicationGate
{
    public function isCleared(string $kbEntryId): LegalPublicationVerdict;
}
