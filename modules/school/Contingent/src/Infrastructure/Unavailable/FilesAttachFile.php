<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Unavailable;

use Contingent\Application\Ports\Files\AttachFile;
use Contingent\Application\Ports\Files\FileData;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class FilesAttachFile implements AttachFile
{
    public function attach(string $fileId, string $attachableType, string $attachableId): FileData
    {
        throw new CapabilityUnavailable('school.files.attach_file.attach', 'files', 'pending:school.files.attach_file.attach');
    }
}
