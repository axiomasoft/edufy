<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Messenger\Infrastructure\Lifecycle\MessengerRetentionHoldReader;

/** Read-only operational detectors of this owner inspect all schools to return violating rows (not a tenant-filtered boolean); no write capability is delegated. Former inline prefix of the platform tenant SQL guard (review A F1). The retention hold reader reads its own holds across schools. */
final class MessengerTenantSqlExemption extends OwnerFrameSqlExemption
{
    protected function selectFramePrefixes(): array
    {
        return [
            'Messenger\\Infrastructure\\Detectors\\',
            MessengerRetentionHoldReader::class,
        ];
    }
}
