<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Unavailable;

use Contingent\Application\Ports\Files\ReplaceAttachments;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class FilesReplaceAttachments implements ReplaceAttachments
{
    public function replace(string $attachableType, string $attachableId, array $fileIds): void
    {
        throw new CapabilityUnavailable('school.files.replace_attachments.replace', 'files', 'pending:school.files.replace_attachments.replace');
    }
}
