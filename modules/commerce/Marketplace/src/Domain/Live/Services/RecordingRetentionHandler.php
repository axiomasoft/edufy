<?php

declare(strict_types=1);

namespace Marketplace\Domain\Live\Services;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Illuminate\Support\Facades\DB;
use Marketplace\Domain\Live\Models\MktRecordingDestruction;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Marketplace\Infrastructure\Composition\OwnerAdmission;
use Marketplace\Infrastructure\Lifecycle\MktLiveRecordingRetentionPolicy;

final class RecordingRetentionHandler
{
    public static function register(LifecycleRegistrar $registry): void
    {
        $registry->register(model: MktLiveSession::class, policy: MktLiveRecordingRetentionPolicy::class);
    }

    /**
     * @param  array<string, mixed>|null  $evidence
     */
    public function recordDestruction(
        MktLiveSession $session,
        string $recordingFileId,
        CarbonImmutable $destroyedAt,
        string $basis,
        ?array $evidence = null,
    ): void {
        OwnerAdmission::require('commerce.domain.live.services.recordingretentionhandler.recordDestruction');
        MktRecordingDestruction::query()->create([
            'live_session_id' => $session->id,
            'recording_file_id' => $recordingFileId,
            'destroyed_at' => $destroyedAt,
            'basis' => $basis,
            'evidence' => $evidence,
        ]);
    }

    public function purgeSessionRecording(MktLiveSession $session, CarbonImmutable $at): void
    {
        $fileId = $session->recording_file_id;
        if ($fileId === null || $fileId === '') {
            return;
        }

        OwnerAdmission::require('commerce.domain.live.services.recordingretentionhandler.purgeSessionRecording');
        DB::transaction(function () use ($session, $fileId, $at): void {
            $locked = MktLiveSession::query()->lockForUpdate()->findOrFail($session->id);
            if ($locked->recording_file_id !== $fileId) {
                return;
            }

            $this->recordDestruction(
                session: $locked,
                recordingFileId: $fileId,
                destroyedAt: $at,
                basis: 'retention',
                evidence: ['setting_key' => 'privacy.mkt_live_recording_retention_days'],
            );

            $locked->forceFill(['recording_file_id' => null])->save();
        });
    }
}
