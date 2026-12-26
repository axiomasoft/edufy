<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Jobs;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\MinistryStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class ExpireMinistryMembershipsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;
    use SerializesModels {
        __serialize as private serializeModels;
        __unserialize as private unserializeModels;
    }

    public function __construct()
    {
        RuntimeOwnerAdmission::requireFor('government.membership.expire', null);
    }

    public function __serialize(): array
    {
        RuntimeOwnerAdmission::requireFor('government.membership.expire', null);

        return $this->serializeModels();
    }

    public function __unserialize(array $values): void
    {
        RuntimeOwnerAdmission::requireFor('government.membership.expire', null);
        $this->unserializeModels($values);
    }

    public function handle(): void
    {
        RuntimeOwnerAdmission::requireFor('government.membership.expire', null);
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            MinistryStaff::query()->where('is_active', true)->where('expires_at', '<', today()->toDateString())
                ->orderBy('id')->chunkById(100, function ($memberships): void {
                    foreach ($memberships as $membership) {
                        app(MinistryVettingProcess::class)->expire(membershipId: $membership->id);
                    }
                });
        });
    }
}
