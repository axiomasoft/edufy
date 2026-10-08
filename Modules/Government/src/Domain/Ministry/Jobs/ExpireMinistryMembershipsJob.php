<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Jobs;

use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\MinistryStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Platform\Contracts\TenantContext;

final class ExpireMinistryMembershipsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        app(TenantContext::class)->runPlatform(function (): void {
            MinistryStaff::query()->where('is_active', true)->where('expires_at', '<', today()->toDateString())
                ->orderBy('id')->chunkById(100, function ($memberships): void {
                    foreach ($memberships as $membership) {
                        app(MinistryVettingProcess::class)->expire(membershipId: $membership->id);
                    }
                });
        });
    }
}
