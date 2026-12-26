<?php

declare(strict_types=1);

namespace Marketplace\Domain\Live\Actions;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Domain\Live\Services\LiveSessionGuard;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktLiveSession;

final readonly class CompleteLiveSession
{
    public function __construct(
        private TenantContext $tenant,
        private LiveSessionGuard|false|null $guard = null,
    ) {}

    public function handle(string $sessionId, ?string $recordingFileId = null): void
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.live.actions.completelivesession.handle', 'commerce');
        $this->tenant->runFor(TenantKey::platform(), function () use ($sessionId, $recordingFileId): void {
            DB::transaction(function () use ($sessionId, $recordingFileId): void {
                DB::statement("SET LOCAL lock_timeout = '1s'");
                DB::select(
                    query: 'select pg_advisory_xact_lock(hashtextextended(?, 0))',
                    bindings: ['mkt_live_session:'.$sessionId],
                );
                $session = MktLiveSession::query()->lockForUpdate()->findOrFail($sessionId);
                if ($session->status === MktLiveSessionStatus::Completed) {
                    if ($recordingFileId === null || $recordingFileId === $session->recording_file_id) {
                        return;
                    }

                    throw new LogicException('Live session recording is already bound.');
                }

                if ($session->status !== MktLiveSessionStatus::Live) {
                    throw new LogicException('Live session is not live.');
                }

                if ($recordingFileId !== null) {
                    $session->recording_file_id = $recordingFileId;
                }

                RuntimeOwnerAdmission::resolveCollaborator($this->guard, LiveSessionGuard::class)->assertCanComplete(session: $session);
                $session->forceFill(['status' => MktLiveSessionStatus::Completed])->save();
            });
        });
    }
}
