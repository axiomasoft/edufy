<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/AuditReadFeed (owner: platform); owner integration pending. */
interface AuditReadFeed
{
    /** @return list<array{key: AuditKey, record: AuditRecord}> */
    public function forAction(string $action): array;
}
