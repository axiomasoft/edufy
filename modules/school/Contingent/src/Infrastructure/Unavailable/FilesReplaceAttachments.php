<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Unavailable;

use Contingent\Application\Ports\Files\ReplaceAttachments;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: files capability is not available in the school service until pending:B3.1; every call throws before any SQL/IO. */
final class FilesReplaceAttachments implements ReplaceAttachments
{
    public function replace(string $attachableType, string $attachableId, array $fileIds): void
    {
        throw new CapabilityUnavailable('school.files.replace_attachments.replace', 'files', 'pending:school.files.replace_attachments.replace');
    }
}
