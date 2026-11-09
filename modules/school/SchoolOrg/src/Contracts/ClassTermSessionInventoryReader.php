<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Implemented/bound by Journal, which already requires SchoolOrg. Fresh read on every invocation. */
interface ClassTermSessionInventoryReader
{
    public function read(ClassTermContext $context, string $actorId, ?string $expectedRevision = null, int $rowLimit = 10000): ClassTermSessionInventory;
}
