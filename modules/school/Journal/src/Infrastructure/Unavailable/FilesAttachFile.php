<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Files\AttachFile;
use Journal\Application\Ports\Files\FileData;

/** A2.5: files capability is not available in the school service until pending:B3.1; every call throws before any SQL/IO. */
final class FilesAttachFile implements AttachFile
{
    public function attach(string $fileId, string $attachableType, string $attachableId): FileData
    {
        throw new CapabilityUnavailable('school.files.attach_file.attach', 'files', 'pending:school.files.attach_file.attach');
    }
}
