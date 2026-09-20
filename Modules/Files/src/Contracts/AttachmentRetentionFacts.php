<?php

declare(strict_types=1);

namespace Files\Contracts;

use Platform\Contracts\RetentionHoldLookupFailed;

interface AttachmentRetentionFacts
{
    /** @throws RetentionHoldLookupFailed */
    public function hasLegalHold(string $attachableType, string $attachableId): bool;

    /** @throws RetentionHoldLookupFailed */
    public function hasFinalizedAttachment(string $attachableType, string $attachableId): bool;
}
