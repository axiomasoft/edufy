<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

interface RetentionHoldReader
{
    /**
     * @return ?string skip reason, or null when this owner has no hold
     *
     * @throws RetentionHoldLookupFailed
     */
    public function skipReason(string $table, string $rowId): ?string;
}
