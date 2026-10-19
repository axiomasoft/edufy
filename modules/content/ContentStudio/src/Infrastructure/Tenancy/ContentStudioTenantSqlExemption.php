<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;

/** Read-only operational detectors of this owner inspect all schools to return violating rows (not a tenant-filtered boolean); no write capability is delegated. Former inline prefix of the platform tenant SQL guard (review A F1). */
final class ContentStudioTenantSqlExemption extends OwnerFrameSqlExemption
{
    protected function selectFramePrefixes(): array
    {
        return [
            'ContentStudio\\Infrastructure\\Detectors\\',
        ];
    }
}
