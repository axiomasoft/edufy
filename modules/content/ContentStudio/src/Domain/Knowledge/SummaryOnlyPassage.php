<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge;

use ContentStudio\Infrastructure\KnowKit\R1SummaryArtifact;

final readonly class SummaryOnlyPassage
{
    public function __construct(public R1SummaryArtifact $summary) {}

    /** A missing digest leaves this source unavailable, even if a full text exists. */
    public static function fromIndex(?R1SummaryArtifact $summary): ?self
    {
        return $summary === null ? null : new self($summary);
    }
}
