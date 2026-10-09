<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** A2.4 consumer port (identity capability, pending:B2.1): ensure the identity erasure tombstone account exists (replaces Identity Application\Users\UserRecordWriter) */
interface ErasureTombstones
{
    public function ensureErasureTombstone(string $tombstoneId): void;
}
