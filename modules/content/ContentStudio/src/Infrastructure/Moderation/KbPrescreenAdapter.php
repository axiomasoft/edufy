<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Moderation;

use ContentStudio\Application\Knowledge\Publication\KbPrescreenOutcome;
use ContentStudio\Application\Knowledge\Publication\KbPublicationBinding;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class KbPrescreenAdapter
{
    public function __construct(private KbPublicationBinding $binding) {}

    /** @param array<string, mixed> $snapshot */
    public function screen(string $entryId, array $snapshot): KbPrescreenOutcome
    {
        OwnerAdmission::require('content.infrastructure.moderation.kbprescreenadapter.screen');

        return $this->binding->prepare($entryId);
    }
}
