<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface AuditReadFeed
{
    /** @return list<array{key: AuditKey, record: AuditRecord}> */
    public function forAction(string $action): array;
}
