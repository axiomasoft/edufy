<?php

declare(strict_types=1);

namespace Moderation\Domain\Events;

trait HasSanctionRevision
{
    public function aggregateId(): string
    {
        return $this->jsonSerialize()['payload']['sanction_id'];
    }

    public function aggregateRevision(): int
    {
        return $this->jsonSerialize()['payload']['sanction_revision'];
    }
}
