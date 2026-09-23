<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class RevokePurchaseAccess
{
    public function __construct(private StateMachinePort $machines, private TenantContext $tenant) {}

    public function execute(string $purchaseId, string $actorId): void
    {
        $this->tenant->runPlatform(fn (): string => $this->machines->fire(
            edge: 'course.revoke_access',
            subjectType: 'mkt_purchase',
            subjectId: $purchaseId,
            actorId: $actorId,
        ));
    }

    /** @param array<string, mixed> $subject */
    public function recorded(array $subject): null
    {
        return null;
    }
}
