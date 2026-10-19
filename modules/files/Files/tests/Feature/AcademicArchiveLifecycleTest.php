<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Files\Contracts\Hold;
use Files\Contracts\ReleaseHold;
use Files\Domain\Models\File;
use Files\Infrastructure\Erasure\FileErasureHandler;
use Files\Infrastructure\Lifecycle\FileRetentionPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('writes and releases an academic archive hold without another service', function (): void {
    DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
    DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$ BEGIN RETURN; END $$;
SQL);
    $school = (string) Str::uuid7();
    $actor = (string) Str::uuid7();
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor): void {
        $file = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
        $held = app(Hold::class)->hold(fileId: $file->id, until: now()->addDays(730), reason: 'academic_archive');
        expect($held->retentionHoldReason)->toBe('academic_archive')->and($held->retentionHoldUntil)->not->toBeNull();
        $released = app(ReleaseHold::class)->release(fileId: $file->id);
        expect($released->retentionHoldReason)->toBeNull();
    });
});

it('keeps erasure and retention settings fail-closed', function (): void {
    expect(fn () => app(FileErasureHandler::class))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => app(FileRetentionPolicy::class))->toThrow(CapabilityUnavailable::class);
});
