<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Files\Contracts\AttachFile;
use Files\Contracts\AttachmentKind;
use Files\Contracts\FileData;
use Files\Contracts\FileVisibility;
use Files\Contracts\HasAttachment;
use Files\Contracts\Hold;
use Files\Contracts\PublishFile;
use Files\Contracts\ReleaseHold;
use Files\Contracts\ResolveDownload;
use Files\Contracts\ScanStatus;
use Files\Contracts\UploadFile;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Journal\Contracts\AbsenceInput;
use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Tests\Feature\Marks\JournalFixture;
use Platform\Contracts\SettingsPort;
use SchoolOrg\Domain\Models\School;

function uploadedFile(array $fixture): FileData
{
    return app(UploadFile::class)->upload(
        disk: 'testing',
        storageKey: 'proofs/'.$fixture['student']->id.'.pdf',
        originalName: 'proof.pdf',
        mime: 'application/pdf',
        sizeBytes: 1024,
        kind: AttachmentKind::Document,
        uploadedBy: $fixture['student']->id,
        schoolId: $fixture['school']->id,
    );
}

function attachmentEpisode(array $fixture): AbsenceEpisode
{
    return AbsenceEpisode::factory()->create([
        'school_id' => $fixture['school']->id,
        'student_id' => $fixture['student']->id,
        'declared_by' => $fixture['teacher']->id,
    ]);
}

it('enforces the 4 × 4 scan-status and file-visibility access matrix', function (): void {
    $fixture = JournalFixture::make();

    JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
        $file = uploadedFile($fixture);
        $episode = attachmentEpisode($fixture);
        app(AttachFile::class)->attach(fileId: $file->id, attachableType: AbsenceEpisode::class, attachableId: $episode->id);

        foreach (ScanStatus::cases() as $status) {
            foreach (FileVisibility::cases() as $visibility) {
                File::query()->findOrFail($file->id)->forceFill(['scan_status' => $status, 'visibility' => $visibility])->save();
                $resolvedForUploader = app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $fixture['student']->id);
                $resolvedForParent = app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $fixture['parent']->id);

                if ($status === ScanStatus::Infected) {
                    expect($resolvedForUploader)->toBeNull();
                } elseif ($status === ScanStatus::Pending) {
                    expect($resolvedForUploader?->id)->toBe($file->id);
                } else {
                    expect($resolvedForUploader?->id)->toBe($file->id);
                }

                expect($resolvedForParent)->toBeNull();
            }
        }
    });
});

it('does not let a public file expand a non-public owner visibility and rejects unauthorized publication', function (): void {
    $fixture = JournalFixture::make();

    JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
        $file = uploadedFile($fixture);
        $episode = attachmentEpisode($fixture);
        app(AttachFile::class)->attach(fileId: $file->id, attachableType: AbsenceEpisode::class, attachableId: $episode->id);
        File::query()->findOrFail($file->id)->forceFill(['scan_status' => ScanStatus::Clean])->save();

        expect(fn () => app(PublishFile::class)->publish(fileId: $file->id, actorId: $fixture['parent']->id))
            ->toThrow(LogicException::class);

        File::query()->findOrFail($file->id)->forceFill(['visibility' => FileVisibility::Public])->save();

        expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $fixture['parent']->id))->toBeNull();
    });
});

it('rejects an unregistered attachable type and isolates a school file from another school', function (): void {
    $fixture = JournalFixture::make();
    $file = JournalFixture::run(fixture: $fixture, operation: fn (): FileData => uploadedFile($fixture));

    JournalFixture::run(fixture: $fixture, operation: function () use ($file): void {
        expect(fn () => app(AttachFile::class)->attach(fileId: $file->id, attachableType: 'unknown.type', attachableId: '00000000-0000-0000-0000-000000000001'))
            ->toThrow(LogicException::class);
    });

    $otherSchool = School::factory()->create();
    app(TenantContext::class)->runForSchool(schoolId: $otherSchool->id, operation: function () use ($file): void {
        expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: (string) User::factory()->create()->id))->toBeNull();
    });
});

it('writes and releases retention holds only through the Files contracts', function (): void {
    $fixture = JournalFixture::make();

    JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
        $file = uploadedFile($fixture);
        $held = app(Hold::class)->hold(fileId: $file->id, until: CarbonImmutable::now()->addDays(7), reason: 'investigation');

        expect($held->retentionHoldReason)->toBe('investigation')
            ->and($held->retentionHoldUntil)->not->toBeNull();

        $released = app(ReleaseHold::class)->release(fileId: $file->id);

        expect($released->retentionHoldReason)->toBeNull()
            ->and($released->retentionHoldUntil)->toBeNull();
    });
});

it('enforces an absence proof only when the school setting requires it', function (): void {
    $fixture = JournalFixture::make(conduct: false);

    JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
        $writer = app(AttendanceWriter::class);
        $input = new AbsenceInput(studentId: $fixture['student']->id, startsOn: '2026-09-14', endsOn: '2026-09-14', reason: 'sick');
        expect($writer->declare(input: $input, actorId: $fixture['teacher']->id))->toBeString();

        app(SettingsPort::class)->put(key: 'jrn.excused_absence_requires_proof', level: 'school', scopeId: $fixture['school']->id, value: true);
        expect(fn () => $writer->declare(input: $input, actorId: $fixture['teacher']->id))->toThrow(JournalException::class);

        $file = uploadedFile($fixture);
        $withProof = new AbsenceInput(studentId: $fixture['student']->id, startsOn: '2026-09-15', endsOn: '2026-09-15', reason: 'sick', documentFileId: $file->id);
        $episodeId = $writer->declare(input: $withProof, actorId: $fixture['teacher']->id);

        expect(app(HasAttachment::class)->hasAttachment(attachableType: AbsenceEpisode::class, attachableId: $episodeId))->toBeTrue();
    });
});
