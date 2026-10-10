<?php

declare(strict_types=1);

namespace Files\Application;

use Edufy\Runtime\Capabilities;
use Files\Application\Downloads\DownloadAuthorization;
use Files\Application\Downloads\DownloadDenied;
use Files\Contracts\FileData;
use Files\Contracts\ResolveDownload as ResolveDownloadContract;
use Files\Domain\Models\File;

final readonly class ResolveDownload implements ResolveDownloadContract
{
    public function __construct(
        private DownloadAuthorization $authorization,
        private Capabilities $manifest,
    ) {
        $this->manifest->requireCapability('files.attachments.owner-contract');
    }

    public function resolve(string $fileId, string $actorId): ?FileData
    {
        $this->manifest->requireCapability('files.attachments.owner-contract');
        $file = File::query()->find($fileId);
        if (! $file instanceof File) {
            return null;
        }
        try {
            $this->authorization->assertAllowed(
                file: $file,
                callerService: (string) ($file->owner_service ?? ''),
                principal: $actorId,
                purpose: 'downloads.authorize',
                expectedRevision: null,
            );
        } catch (DownloadDenied) {
            return null;
        }

        return $file->toData();
    }
}
