<?php

declare(strict_types=1);

namespace Marketplace\Domain\Live\Actions;

use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Contracts\LiveConferenceProvider;
use Marketplace\Domain\Live\Services\LiveSessionGuard;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Platform\Contracts\TenantContext;

final readonly class StartLiveSession
{
    public function __construct(
        private TenantContext $tenant,
        private LiveSessionGuard $guard,
        private LiveConferenceProvider $conference,
    ) {}

    public function handle(string $sessionId): void
    {
        $this->tenant->runPlatform(function () use ($sessionId): void {
            if (! $this->conference->isConfigured()) {
                throw new LogicException('Live conference provider is not configured.');
            }

            DB::transaction(function () use ($sessionId): void {
                DB::statement("SET LOCAL lock_timeout = '1s'");
                DB::select(
                    query: 'select pg_advisory_xact_lock(hashtextextended(?, 0))',
                    bindings: ['mkt_live_session:'.$sessionId],
                );
                $session = MktLiveSession::query()->lockForUpdate()->findOrFail($sessionId);
                if ($session->status === MktLiveSessionStatus::Live) {
                    return;
                }

                if ($session->status !== MktLiveSessionStatus::Scheduled) {
                    throw new LogicException('Live session is not scheduled.');
                }

                $this->guard->assertCanStart(session: $session);

                $session->forceFill(['status' => MktLiveSessionStatus::Live])->save();
            });
        });
    }
}
