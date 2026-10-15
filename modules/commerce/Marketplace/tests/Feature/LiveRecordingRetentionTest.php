<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;
use Marketplace\Domain\Live\Models\MktRecordingDestruction;
use Marketplace\Domain\Live\Services\RecordingRetentionHandler;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktLiveSession;

require_once __DIR__.'/live-helpers.php';

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        marketCanonicalReferenceDouble();
        marketEnsureAdultThreshold();
    });
});

// F-93 (zero retention = perpetual storage) is enforced by the settings owner: Platform SettingsHierarchyTest.

it('creates a destruction carrier when retention purges a recording', function (): void {
    $sessionId = app(TenantContext::class)->runFor(TenantKey::platform(), function (): string {
        $fileId = (string) Str::uuid(); // Files-owned id: opaque reference only

        $session = MktLiveSession::factory()->create([
            'status' => MktLiveSessionStatus::Completed,
            'recording_file_id' => $fileId,
            'updated_at' => CarbonImmutable::now('UTC')->subYears(2),
        ]);

        return $session->id;
    });

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($sessionId): void {
        $locked = MktLiveSession::query()->findOrFail($sessionId);
        app(RecordingRetentionHandler::class)->purgeSessionRecording(
            session: $locked,
            at: CarbonImmutable::now('UTC'),
        );
    });

    expect(MktRecordingDestruction::query()->where('live_session_id', $sessionId)->count())->toBe(1);
    expect(MktLiveSession::query()->findOrFail($sessionId)->recording_file_id)->toBeNull();

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($sessionId): void {
        $locked = MktLiveSession::query()->findOrFail($sessionId);
        app(RecordingRetentionHandler::class)->purgeSessionRecording(
            session: $locked,
            at: CarbonImmutable::now('UTC'),
        );
    });

    expect(MktRecordingDestruction::query()->where('live_session_id', $sessionId)->count())->toBe(1);
});
