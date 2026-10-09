<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use DateTimeImmutable;

final class PublicationReport
{
    public ?string $legalOutcome = null;

    public ?string $qaOutcome = null;

    public ?string $ageOutcome = null;

    public ?string $entitlementOutcome = null;

    public ?DateTimeImmutable $manifestCapturedAt = null;

    public ?string $blockingGuard = null;

    public function entitlementLine(): ?string
    {
        return $this->entitlementOutcome;
    }
}
