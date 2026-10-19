<?php

declare(strict_types=1);

namespace Marketplace\Domain\Live\Actions;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

final readonly class CancelLiveSession
{
    public function __construct(private TenantContext $tenant) {}

    public function handle(string $sessionId): void
    {
        OwnerAdmission::require('commerce.domain.live.actions.cancellivesession.handle');
        $this->tenant->runFor(TenantKey::platform(), function () use ($sessionId): void {
            DB::transaction(function () use ($sessionId): void {
                $session = MktLiveSession::query()->lockForUpdate()->findOrFail($sessionId);
                if (in_array($session->status, [MktLiveSessionStatus::Completed, MktLiveSessionStatus::Cancelled], true)) {
                    throw new LogicException('Live session cannot be cancelled.');
                }

                $session->forceFill(['status' => MktLiveSessionStatus::Cancelled])->save();
            });
        });
    }
}
