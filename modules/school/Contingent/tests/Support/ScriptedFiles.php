<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use Contingent\Application\Ports\Files\AttachFile;
use Contingent\Application\Ports\Files\AttachmentKind;
use Contingent\Application\Ports\Files\FileData;
use Contingent\Application\Ports\Files\FileVisibility;
use Contingent\Application\Ports\Files\ReplaceAttachments;
use Contingent\Application\Ports\Files\ScanStatus;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Str;

/**
 * C1.1: Files owns uploads and attachments (B3/K2). Contingent component tests script the Files owner at its two
 * commands (files.attach_file.attach, files.replace_attachments.replace) and read back what the school asked for;
 * the wire adapters themselves are covered by tests/Unit/Clients/Files against the contract double.
 */
final class ScriptedFiles implements AttachFile, ReplaceAttachments
{
    /** @var array<string, array{type: ?string, id: ?string, school: ?string}> */
    private array $files = [];

    public static function bind(): self
    {
        $files = new self;
        app()->instance(AttachFile::class, $files);
        app()->instance(ReplaceAttachments::class, $files);

        return $files;
    }

    /** An uploaded, not yet attached file of the Files owner. */
    public function upload(?string $schoolId): string
    {
        $id = (string) Str::uuid7();
        $this->files[$id] = ['type' => null, 'id' => null, 'school' => $schoolId];

        return $id;
    }

    /** @return array{type: ?string, id: ?string} */
    public function attachment(string $fileId): array
    {
        return ['type' => $this->files[$fileId]['type'] ?? null, 'id' => $this->files[$fileId]['id'] ?? null];
    }

    public function attach(string $fileId, string $attachableType, string $attachableId): FileData
    {
        $current = $this->files[$fileId] ?? null;
        if ($current !== null && $current['id'] !== null && ($current['type'] !== $attachableType || $current['id'] !== $attachableId)) {
            // The owner rejects a file already bound to another carrier; HttpFilesAttachFile maps a reject this way.
            throw new CapabilityUnavailable('school.files.attach_file.attach', 'files', 'wire:rejected:rejected');
        }
        $this->files[$fileId] = ['type' => $attachableType, 'id' => $attachableId, 'school' => $this->files[$fileId]['school'] ?? null];

        return new FileData(id: $fileId, schoolId: $this->files[$fileId]['school'], uploadedBy: (string) Str::uuid7(), disk: 'testing',
            storageKey: 'scripted/'.$fileId, originalName: 'scan.pdf', mime: 'application/pdf', sizeBytes: 1, kind: AttachmentKind::Document,
            scanStatus: ScanStatus::Clean, visibility: FileVisibility::Private, attachableType: $attachableType, attachableId: $attachableId,
            expiresAt: null, retentionHoldUntil: null, retentionHoldReason: null);
    }

    public function replace(string $attachableType, string $attachableId, array $fileIds): void
    {
        foreach ($this->files as $id => $file) {
            if ($file['type'] === $attachableType && $file['id'] === $attachableId && ! in_array($id, $fileIds, true)) {
                $this->files[$id]['type'] = $this->files[$id]['id'] = null;
            }
        }
        foreach ($fileIds as $fileId) {
            $this->attach($fileId, $attachableType, $attachableId);
        }
    }
}
