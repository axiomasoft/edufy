<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Marketplace\Domain\Live\Services\RecordingRetentionHandler;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\RetentionPolicy;
use Platform\Contracts\RetentionResult;

final readonly class MktLiveRecordingRetentionPolicy implements RetentionPolicy
{
    public function __construct(
        private RetentionDays $retention,
        private RecordingRetentionHandler $destruction,
    ) {}

    public function model(): string
    {
        return MktLiveSession::class;
    }

    public function mechanism(): string
    {
        return 'purge';
    }

    public function settingKey(): string
    {
        return 'privacy.mkt_live_recording_retention_days';
    }

    public function guards(): array
    {
        return ['investigation', 'legal_hold'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        $result = new RetentionResult;
        $days = $this->retention->days(key: $this->settingKey());
        $cutoff = $at->subDays($days);

        foreach (
            MktLiveSession::query()
                ->where('status', MktLiveSessionStatus::Completed)
                ->whereNotNull('recording_file_id')
                ->where('updated_at', '<', $cutoff)
                ->orderBy('id')
                ->lazyById(100) as $session
        ) {
            /** @var MktLiveSession $session */
            $result->candidates++;
            $this->destruction->purgeSessionRecording(session: $session, at: $at);
            $result->purged++;
        }

        return $result;
    }
}
