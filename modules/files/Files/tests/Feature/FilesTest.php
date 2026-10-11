<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Application\AttachFile;
use Files\Application\Downloads\DownloadAuthorization;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\Scans\ScanRecords;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\FileVisibility;
use Files\Contracts\Hold;
use Files\Contracts\PublishFile;
use Files\Contracts\ReleaseHold;
use Files\Contracts\ResolveDownload;
use Files\Contracts\ScanStatus;
use Files\Domain\Models\File;
use Files\Infrastructure\Registry\FilesLocalVisibility;
use Files\Tests\Support\AllowPermission;
use Files\Tests\Support\FixedActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function filesHoldSchool(): string
{
    DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
    DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$ BEGIN RETURN; END $$;
SQL);
    $permission = new AllowPermission;
    app()->instance(ObjectPermission::class, $permission);
    app()->instance(CanonicalActor::class, new FixedActor);

    return '01920000-0000-7000-8000-0000000000a1';
}

it('does not download pending, infected, or skipped bytes and does not let public visibility skip permission', function (): void {
    $school = filesHoldSchool();
    $actor = (string) Str::uuid7();
    $object = (string) Str::uuid7();
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor, $object): void {
        $file = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
        app(AttachFile::class)->attachFor($file->id, 'note', $object, 'school', 'downloads.authorize', null);
        $resolve = app(ResolveDownload::class);

        expect($resolve->resolve($file->id, $actor))->toBeNull();

        foreach ([ScanStatus::Infected, ScanStatus::Skipped] as $status) {
            app(ScanRecords::class)->record($file->id, $status);
            expect($resolve->resolve($file->id, $actor))->toBeNull();
        }

        app(ScanRecords::class)->record($file->id, ScanStatus::Clean);
        $file->forceFill(['visibility' => FileVisibility::Public])->save();
        expect($resolve->resolve($file->id, $actor)?->id)->toBe($file->id);

        $permission = app(ObjectPermission::class);
        expect($permission)->toBeInstanceOf(AllowPermission::class);
        $permission->allow = false;
        expect($resolve->resolve($file->id, $actor))->toBeNull();
    });
});

it('rejects publication without a files-local owner policy and isolates another school', function (): void {
    $school = filesHoldSchool();
    $actor = (string) Str::uuid7();
    $object = (string) Str::uuid7();
    $fileId = app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor, $object): string {
        $file = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
        app(AttachableRegistry::class)->register(attachableType: 'Files\\LocalCarrier', visibility: new FilesLocalVisibility);
        app(AttachFile::class)->attachFor($file->id, 'Files\\LocalCarrier', $object, 'school', 'downloads.authorize', null);
        app(ScanRecords::class)->record($file->id, ScanStatus::Clean);
        expect(fn () => app(PublishFile::class)->publish($file->id, $actor))->toThrow(LogicException::class);

        return $file->id;
    });
    $other = (string) Str::uuid7();
    app(TenantContext::class)->runFor(new TenantKey('school', $other), function () use ($fileId, $actor): void {
        expect(app(ResolveDownload::class)->resolve($fileId, $actor))->toBeNull();
    });
});

it('writes and releases retention holds only through the Files contracts', function (): void {
    $school = filesHoldSchool();
    $actor = (string) Str::uuid7();
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor): void {
        $file = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
        $held = app(Hold::class)->hold(fileId: $file->id, until: now()->addDays(7), reason: 'investigation');
        expect($held->retentionHoldReason)->toBe('investigation')->and($held->retentionHoldUntil)->not->toBeNull();
        $released = app(ReleaseHold::class)->release(fileId: $file->id);
        expect($released->retentionHoldReason)->toBeNull()->and($released->retentionHoldUntil)->toBeNull();
    });
});

it('uses download authorization for a clean current verdict only', function (): void {
    $school = filesHoldSchool();
    $actor = (string) Str::uuid7();
    $object = (string) Str::uuid7();
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor, $object): void {
        $file = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor, 'sha256' => hash('sha256', 'x')]);
        app(AttachFile::class)->attachFor($file->id, 'note', $object, 'school', 'downloads.authorize', 1);
        app(ScanRecords::class)->record($file->id, ScanStatus::Clean);
        $file->refresh();
        $receipt = app(DownloadAuthorization::class)->authorize($file, 'school', $actor, $actor, 'downloads.authorize', (int) $file->scan_revision, 'school', $school);
        expect($receipt->sha256)->toBe($file->sha256)->and($receipt->id)->not->toContain('/');
    });
});
