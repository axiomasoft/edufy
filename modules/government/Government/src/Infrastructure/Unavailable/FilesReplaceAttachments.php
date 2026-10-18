<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\Files\ReplaceAttachments;

/** A2.5: files capability is not available in the government service until pending:B3.1; every call throws before any SQL/IO. */
final class FilesReplaceAttachments implements ReplaceAttachments
{
    public function replace(string $attachableType, string $attachableId, array $fileIds): void
    {
        throw new CapabilityUnavailable('government.files.replace_attachments.replace', 'files', 'pending:government.files.replace_attachments.replace');
    }
}
