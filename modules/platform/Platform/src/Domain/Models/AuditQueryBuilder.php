<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Edufy\Kernel\Tenancy\TenantQueryBuilder;
use LogicException;

/** Audit restrictions stay with the audit owner, before any SQL. */
final class AuditQueryBuilder extends TenantQueryBuilder
{
    public function update(array $values)
    {
        throw new LogicException('AuditLog — append-only.');
    }

    public function delete()
    {
        throw new LogicException('AuditLog — append-only.');
    }

    public function find($id, $columns = ['*'])
    {
        throw new LogicException('AuditLog адресуется полным AuditKey, find(id) запрещён.');
    }
}
