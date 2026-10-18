<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Files\AttachFile;
use Journal\Application\Ports\Files\FileData;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class FilesAttachFile implements AttachFile
{
    public function attach(string $fileId, string $attachableType, string $attachableId): FileData
    {
        throw new CapabilityUnavailable('school.files.attach_file.attach', 'files', 'pending:school.files.attach_file.attach');
    }
}
