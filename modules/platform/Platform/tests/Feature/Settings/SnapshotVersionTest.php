<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;

// T3 (settings-invariants S3): version = max(change_seq) of the keys; monotonic, forget raises it, other keys do not.
beforeEach(function (): void {
    config(['cache.default' => 'array']);
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
});

function snapshotVersion(): int
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), fn (): int => app(SettingsPort::class)->snapshot(['privacy.att_retention_days'])['version']);
}

it('raises the version on put and forget of the key, not on another key or an unchanged catalog sync', function (): void {
    $settings = app(SettingsPort::class);
    $start = snapshotVersion();
    expect($start)->toBeGreaterThan(0);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($settings, $start): void {
        $settings->put(key: 'privacy.att_retention_days', level: 'platform', scopeId: null, value: 1000);
        $afterPut = snapshotVersion();
        expect($afterPut)->toBeGreaterThan($start);

        $settings->put(key: 'msg.parent_teacher_hours', level: 'platform', scopeId: null, value: ['from' => '08:00', 'to' => '20:00']);
        expect(snapshotVersion())->toBe($afterPut);

        $settings->forget(key: 'privacy.att_retention_days', level: 'platform', scopeId: null);
        $afterForget = snapshotVersion();
        expect($afterForget)->toBeGreaterThan($afterPut);

        $this->seed(SetDefinitionsSeeder::class);
        expect(snapshotVersion())->toBe($afterForget);
    });
});

it('does not raise the version when the writing transaction rolls back', function (): void {
    $settings = app(SettingsPort::class);
    $start = snapshotVersion();
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($settings): void {
        try {
            DB::transaction(function () use ($settings): void {
                $settings->put(key: 'privacy.att_retention_days', level: 'platform', scopeId: null, value: 1000);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }
    });
    expect(snapshotVersion())->toBe($start);
});
