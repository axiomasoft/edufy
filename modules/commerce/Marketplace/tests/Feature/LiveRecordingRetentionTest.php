<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Illuminate\Validation\ValidationException;
use Marketplace\Application\Ports\Platform\SettingsPort;
use Marketplace\Domain\Live\Models\MktRecordingDestruction;
use Marketplace\Domain\Live\Services\RecordingRetentionHandler;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktLiveSession;

require_once __DIR__.'/live-helpers.php';

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        marketEnsureAdultThreshold();
    });
});

it('rejects zero retention days as perpetual storage (F-93)', function (): void {
    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(SettingsPort::class)->put(
        key: 'privacy.mkt_live_recording_retention_days',
        level: 'platform',
        scopeId: null,
        value: 0,
    )))->toThrow(ValidationException::class);
});

it('creates a destruction carrier when retention purges a recording', function (): void {
    $sessionId = app(TenantContext::class)->runFor(TenantKey::platform(), function (): string {
        $uploader = User::factory()->create();
        $file = File::factory()->create([
            'school_id' => null,
            'uploaded_by' => $uploader->id,
            'created_at' => CarbonImmutable::now('UTC')->subYears(2),
        ]);

        $session = MktLiveSession::factory()->create([
            'status' => MktLiveSessionStatus::Completed,
            'recording_file_id' => $file->id,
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
