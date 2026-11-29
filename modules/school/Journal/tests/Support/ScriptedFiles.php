<?php

declare(strict_types=1);

namespace Journal\Tests\Support;

use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Str;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Application\Ports\Files\AttachFile;
use Journal\Application\Ports\Files\AttachmentKind;
use Journal\Application\Ports\Files\FileData;
use Journal\Application\Ports\Files\FileVisibility;
use Journal\Application\Ports\Files\HasAttachment;

/**
 * Files owns uploads, attachments and archival holds (K2). Journal component tests script the Files owner at
 * its commands (attach_file.attach, has_attachment, archive_attachments.*) and read back what the school asked for; the
 * wire adapters are covered by tests/Unit/Clients/Files against the contract double.
 */
final class ScriptedFiles implements ArchiveAttachments, AttachFile, HasAttachment
{
    public const string ARCHIVE_HOLD = 'academic_archive';

    /** @var array<string, array{type: ?string, id: ?string, school: ?string, hold: ?string}> */
    private array $files = [];

    /** @var array<string, true> attachable "type:id" archived by the school */
    private array $archived = [];

    /** @var list<?string> */
    public array $archiveKeys = [];

    public bool $unavailable = false;

    public static function current(): self
    {
        if (! app()->bound(self::class)) {
            $files = new self;
            app()->instance(self::class, $files);
            foreach ([ArchiveAttachments::class, AttachFile::class, HasAttachment::class] as $port) {
                app()->instance($port, $files);
            }
        }

        return app(self::class);
    }

    public function upload(?string $schoolId): string
    {
        $id = (string) Str::uuid7();
        $this->files[$id] = ['type' => null, 'id' => null, 'school' => $schoolId, 'hold' => null];

        return $id;
    }

    public function hold(string $fileId): ?string
    {
        return $this->files[$fileId]['hold'] ?? null;
    }

    public function isArchived(string $attachableType, string $attachableId): bool
    {
        return isset($this->archived[$attachableType.':'.$attachableId]);
    }

    public function attach(string $fileId, string $attachableType, string $attachableId): FileData
    {
        $this->assertAvailable('attach_file.attach');
        $current = $this->files[$fileId] ?? ['type' => null, 'id' => null, 'school' => null, 'hold' => null];
        if ($current['id'] !== null && ($current['type'] !== $attachableType || $current['id'] !== $attachableId)) {
            throw new CapabilityUnavailable('school.files.attach_file.attach', 'files', 'wire:rejected:rejected');
        }
        // The owner keeps the archive state: a file attached to an already archived attachable inherits the hold.
        $current['hold'] = $this->isArchived($attachableType, $attachableId) ? self::ARCHIVE_HOLD : $current['hold'];
        $this->files[$fileId] = ['type' => $attachableType, 'id' => $attachableId, 'school' => $current['school'], 'hold' => $current['hold']];

        return new FileData(id: $fileId, schoolId: $current['school'], uploadedBy: (string) Str::uuid7(), disk: 'testing',
            storageKey: 'scripted/'.$fileId, originalName: 'answer.pdf', mime: 'application/pdf', sizeBytes: 1, kind: AttachmentKind::Document,
            visibility: FileVisibility::Private, attachableType: $attachableType, attachableId: $attachableId,
            expiresAt: null, retentionHoldUntil: null, retentionHoldReason: $current['hold']);
    }

    public function hasAttachment(string $attachableType, string $attachableId): bool
    {
        $this->assertAvailable('has_attachment.has_attachment');
        foreach ($this->files as $file) {
            if ($file['type'] === $attachableType && $file['id'] === $attachableId) {
                return true;
            }
        }

        return false;
    }

    public function archive(string $attachableType, string $attachableId, ?string $idempotencyKey = null): void
    {
        $this->archiveKeys[] = $idempotencyKey;
        $this->assertAvailable('archive_attachments.archive');
        $this->archived[$attachableType.':'.$attachableId] = true;
        foreach ($this->files as $id => $file) {
            if ($file['type'] === $attachableType && $file['id'] === $attachableId) {
                $this->files[$id]['hold'] = self::ARCHIVE_HOLD;
            }
        }
    }

    public function releaseExpired(string $attachableType, string $attachableId): bool
    {
        $this->assertAvailable('archive_attachments.release_expired');
        unset($this->archived[$attachableType.':'.$attachableId]);
        foreach ($this->files as $id => $file) {
            if ($file['type'] === $attachableType && $file['id'] === $attachableId && $file['hold'] === self::ARCHIVE_HOLD) {
                $this->files[$id]['hold'] = null;
            }
        }

        return true;
    }

    public function archiveFileIfArchived(string $attachableType, string $attachableId, string $fileId): bool
    {
        $this->assertAvailable('archive_attachments.archive_file_if_archived');
        if (! $this->isArchived($attachableType, $attachableId)) {
            return false;
        }
        if (isset($this->files[$fileId])) {
            $this->files[$fileId]['hold'] = self::ARCHIVE_HOLD;
        }

        return true;
    }

    private function assertAvailable(string $operation): void
    {
        if ($this->unavailable) {
            throw new CapabilityUnavailable('school.files.'.$operation, 'files', 'wire:unavailable:not_applied');
        }
    }
}
