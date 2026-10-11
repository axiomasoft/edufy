<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Application\AttachFile;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\ReplaceAttachments;
use Files\Application\Scans\ScanRecords;
use Files\Contracts\FileVisibility;
use Files\Contracts\ResolveDownload;
use Files\Contracts\ScanStatus;
use Files\Domain\Models\File;
use Files\Tests\Support\AllowPermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('replaces a files-local set atomically and rolls back a foreign or already-bound file', function (): void {
    DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
    DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$ BEGIN RETURN; END $$;
SQL);
    app()->instance(ObjectPermission::class, new AllowPermission);
    $school = (string) Str::uuid7();
    $actor = (string) Str::uuid7();
    $object = (string) Str::uuid7();
    $otherObject = (string) Str::uuid7();
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor, $object, $otherObject): void {
        $old = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
        $next = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
        $bound = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
        app(AttachFile::class)->attachFor($old->id, 'Files\\LocalCarrier', $object, 'school', 'replace_attachments.replace', null);
        app(AttachFile::class)->attachFor($bound->id, 'Files\\LocalCarrier', $otherObject, 'school', 'replace_attachments.replace', null);
        $missing = (string) Str::uuid7();

        expect(fn () => app(ReplaceAttachments::class)->replace('Files\\LocalCarrier', $object, [$next->id, $missing], 'school', 'replace_attachments.replace', null))
            ->toThrow(LogicException::class);
        expect($old->fresh()->attachable_id)->toBe($object)->and($next->fresh()->attachable_id)->toBeNull();

        expect(fn () => app(ReplaceAttachments::class)->replace('Files\\LocalCarrier', $object, [$next->id, $bound->id], 'school', 'replace_attachments.replace', null))
            ->toThrow(LogicException::class);
        expect($old->fresh()->attachable_id)->toBe($object)
            ->and($bound->fresh()->attachable_id)->toBe($otherObject)
            ->and($next->fresh()->attachable_id)->toBeNull();

        app(ReplaceAttachments::class)->replace('Files\\LocalCarrier', $object, [$next->id, $next->id], 'school', 'replace_attachments.replace', null);
        expect(File::query()->where('attachable_id', $object)->count())->toBe(1)
            ->and($next->fresh()->attachable_id)->toBe($object)
            ->and($old->fresh()->attachable_id)->toBeNull();
    });
});

it('does not download a public file from another school', function (): void {
    DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
    DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$ BEGIN RETURN; END $$;
SQL);
    app()->instance(ObjectPermission::class, new AllowPermission);
    $school = (string) Str::uuid7();
    $actor = (string) Str::uuid7();
    $object = (string) Str::uuid7();
    $fileId = app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor, $object): string {
        $file = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
        app(AttachFile::class)->attachFor($file->id, 'note', $object, 'school', 'downloads.authorize', null);
        app(ScanRecords::class)->record($file->id, ScanStatus::Clean);
        $file->forceFill(['visibility' => FileVisibility::Public])->save();
        expect(app(ResolveDownload::class)->resolve($file->id, $actor)?->id)->toBe($file->id);

        return $file->id;
    });
    app(TenantContext::class)->runFor(new TenantKey('school', (string) Str::uuid7()), function () use ($fileId, $actor): void {
        expect(app(ResolveDownload::class)->resolve($fileId, $actor))->toBeNull();
    });
});
