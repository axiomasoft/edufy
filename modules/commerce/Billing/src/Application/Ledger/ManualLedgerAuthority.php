<?php

declare(strict_types=1);

namespace Billing\Application\Ledger;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use LogicException;

final readonly class ManualLedgerAuthority
{
    public function __construct(private AuditPort|false|null $audit = null) {}

    public function assertPlatformActor(bool $isPlatformAdmin, ?string $actorId, string $action): void
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.ledger.manualledgerauthority.assertPlatformActor', 'commerce');
        if ($isPlatformAdmin) {
            return;
        }

        RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->write(new AuditRecord(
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
