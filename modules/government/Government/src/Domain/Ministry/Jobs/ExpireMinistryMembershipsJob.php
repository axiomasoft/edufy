<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Jobs;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\MinistryStaff;
use Government\Infrastructure\Composition\GovernmentAdmission;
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
        GovernmentAdmission::require('government.membership.expire');
    }

    public function __serialize(): array
    {
        GovernmentAdmission::require('government.membership.expire');

        return $this->serializeModels();
    }

    public function __unserialize(array $values): void
    {
        GovernmentAdmission::require('government.membership.expire');
        $this->unserializeModels($values);
    }

    public function handle(): void
    {
        GovernmentAdmission::require('government.membership.expire');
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
