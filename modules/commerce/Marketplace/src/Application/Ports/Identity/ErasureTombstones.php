<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Consumer port (identity capability, integration pending): ensure the identity erasure tombstone account exists (replaces Identity Application\Users\UserRecordWriter) */
interface ErasureTombstones
{
    public function ensureErasureTombstone(string $tombstoneId): void;
}
