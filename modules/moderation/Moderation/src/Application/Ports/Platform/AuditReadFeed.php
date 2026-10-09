<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/AuditReadFeed (owner: platform); disposition pending:B4.1 (A2.4). */
interface AuditReadFeed
{
    /** @return list<array{key: AuditKey, record: AuditRecord}> */
    public function forAction(string $action): array;
}
