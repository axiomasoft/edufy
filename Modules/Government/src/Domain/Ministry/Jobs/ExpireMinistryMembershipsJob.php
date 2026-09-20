<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Jobs;

use Government\Domain\Models\MinistryStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

final class ExpireMinistryMembershipsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $today = Carbon::now()->toDateString();

        MinistryStaff::query()
            ->where(column: 'is_active', operator: '=', value: true)
            ->whereNotNull('revoked_at')
            ->where(column: 'revoked_at', operator: '<=', value: $today)
            ->update([
                'is_active' => false,
            ]);
    }
}
