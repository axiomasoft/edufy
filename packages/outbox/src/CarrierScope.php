<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Tenancy\TenantKey;
use LogicException;

/** Origin metadata of a cross-tenant transport queue, separate from the business payload. */
final class CarrierScope
{
    /** @return array{origin_scope_type: string, origin_scope_id: ?string} */
    public static function columns(TenantKey $key): array
    {
        return ['origin_scope_type' => $key->type, 'origin_scope_id' => $key->id];
    }

    public static function schoolId(object $row): ?string
    {
        if (! is_string($row->origin_scope_type ?? null) || ! property_exists($row, 'origin_scope_id')) {
            throw new LogicException('missing_origin_scope');
        }
        if ($row->origin_scope_id !== null && ! is_string($row->origin_scope_id)) {
            throw new LogicException('invalid_origin_scope');
        }
        $key = new TenantKey($row->origin_scope_type, $row->origin_scope_id);

        // The current integration ABI represents school and explicit platform only. Other origins stay retained.
        return $key->storedId();
    }
}
