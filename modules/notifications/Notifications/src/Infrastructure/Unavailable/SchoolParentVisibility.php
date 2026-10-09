<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use DateTimeImmutable;
use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\School\ParentVisibility;

/** A2.4: school capability is not available in the notifications service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolParentVisibility implements ParentVisibility
{
    public function marks(array $markIds, string $parentId, DateTimeImmutable $at): array
    {
        throw new CapabilityUnavailable('notifications.school.parent_visibility.marks', 'school', 'pending:C1.1');
    }

    public function behavior(array $noteIds, string $parentId, DateTimeImmutable $at): array
    {
        throw new CapabilityUnavailable('notifications.school.parent_visibility.behavior', 'school', 'pending:C1.1');
    }
}
