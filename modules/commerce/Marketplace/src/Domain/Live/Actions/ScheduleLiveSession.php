<?php

declare(strict_types=1);

namespace Marketplace\Domain\Live\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Domain\Live\Services\LiveSessionGuard;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ScheduleLiveSession
{
    public function __construct(
        private TenantContext $tenant,
        private LiveSessionGuard|false|null $guard = null,
    ) {}

    public function handle(
        string $listingId,
        string $authorProfileId,
        CarbonImmutable $startsAt,
        string $timezone,
        ?int $durationMinutes = null,
        ?string $title = null,
        ?bool $recordingRequired = null,
    ): string {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.live.actions.schedulelivesession.handle');
        return $this->tenant->runPlatform(function () use (
            $listingId,
            $authorProfileId,
            $startsAt,
            $timezone,
            $durationMinutes,
            $title,
            $recordingRequired,
        ): string {
            return DB::transaction(function () use (
                $listingId,
                $authorProfileId,
                $startsAt,
                $timezone,
                $durationMinutes,
                $title,
                $recordingRequired,
            ): string {
                $required = $recordingRequired ?? true;
                $session = new MktLiveSession([
                    'id' => (string) Str::uuid7(),
                    'listing_id' => $listingId,
                    'author_profile_id' => $authorProfileId,
                    'title' => $title,
                    'starts_at' => $startsAt,
                    'timezone' => $timezone,
                    'duration_minutes' => $durationMinutes,
                    'recording_required' => $required,
                    'status' => MktLiveSessionStatus::Scheduled,
                ]);

                \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->guard, \Marketplace\Domain\Live\Services\LiveSessionGuard::class)->assertRecordingRequiredIsValid(session: $session, recordingRequired: $required);

                if (\Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->guard, \Marketplace\Domain\Live\Services\LiveSessionGuard::class)->requiresRecording(listingId: $listingId)) {
                    $session->recording_required = true;
                }

                $session->save();

                return $session->id;
            });
        });
    }
}
