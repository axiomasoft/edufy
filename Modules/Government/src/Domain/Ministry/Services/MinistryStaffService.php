<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Services;

use Government\Domain\Models\MinistryStaff;
use Illuminate\Support\Carbon;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\TenantContext;

final readonly class MinistryStaffService
{
    public function __construct(private AuditPort $audit, private TenantContext $tenant) {}

    public function grant(
        string $userId,
        string $ministryId,
        ?string $position,
        ?string $actorId = null,
        ?string $appointedAt = null,
    ): MinistryStaff {
        return $this->tenant->runPlatform(function () use ($userId, $ministryId, $position, $actorId, $appointedAt): MinistryStaff {
            $membership = MinistryStaff::query()->create([
                'user_id' => $userId,
                'ministry_id' => $ministryId,
                'position' => $position,
                'appointed_at' => $appointedAt ?? Carbon::now()->toDateString(),
                'is_active' => true,
                'revoked_at' => null,
            ]);

            $this->audit->write(new AuditRecord(
                action: 'government.ministry_membership.granted',
                actorId: $actorId,
                panel: 'gov',
                accessKind: 'write',
                objectType: 'idt_ministry_staff',
                objectId: $membership->id,
                scopeType: 'ministry',
                scopeId: $ministryId,
                payload: [
                    'user_id' => $userId,
                    'ministry_id' => $ministryId,
                    'position' => $position,
                ],
            ));

            return $membership;
        });
    }

    public function revoke(
        MinistryStaff $membership,
        ?string $actorId = null,
        ?string $revokedAt = null,
    ): MinistryStaff {
        return $this->tenant->runPlatform(function () use ($membership, $actorId, $revokedAt): MinistryStaff {
            $revokedAt ??= Carbon::now()->toDateString();
            $membership->update([
                'is_active' => false,
                'revoked_at' => $revokedAt,
            ]);

            $this->audit->write(new AuditRecord(
                action: 'government.ministry_membership.revoked',
                actorId: $actorId,
                panel: 'gov',
                accessKind: 'write',
                objectType: 'idt_ministry_staff',
                objectId: $membership->id,
                scopeType: 'ministry',
                scopeId: $membership->ministry_id,
                payload: [
                    'user_id' => $membership->user_id,
                    'revoked_at' => $revokedAt,
                ],
            ));

            return $membership->fresh() ?? $membership;
        });
    }
}
