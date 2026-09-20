<?php

declare(strict_types=1);

namespace Billing\Application\Ledger;

use LogicException;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;

final readonly class ManualLedgerAuthority
{
    public function __construct(private AuditPort $audit) {}

    public function assertPlatformActor(bool $isPlatformAdmin, ?string $actorId, string $action): void
    {
        if ($isPlatformAdmin) {
            return;
        }

        $this->audit->write(new AuditRecord(
            action: $action.'.denied',
            actorId: $actorId,
            payload: [
                'result' => 'denied',
                'reason' => 'platform_role_required',
            ],
        ));

        throw new LogicException('Manual ledger writes require a platform role.');
    }
}
