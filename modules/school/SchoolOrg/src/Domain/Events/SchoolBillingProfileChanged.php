<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\RevisionedEvent;

final class SchoolBillingProfileChanged extends DomainEvent implements RevisionedEvent
{
    public static function name(): string
    {
        return 'school.billing_profile.changed';
    }

    public function aggregateId(): string
    {
        return $this->jsonSerialize()['payload']['school_id'];
    }

    public function aggregateRevision(): int
    {
        return $this->jsonSerialize()['payload']['billing_profile_revision'];
    }
}
