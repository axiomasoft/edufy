<?php

declare(strict_types=1);

namespace Edufy\Kernel\Events;

/** Opt-in owner aggregate facts; legacy events retain their unversioned transport metadata. */
interface RevisionedEvent
{
    public function aggregateId(): string;

    public function aggregateRevision(): int;
}
