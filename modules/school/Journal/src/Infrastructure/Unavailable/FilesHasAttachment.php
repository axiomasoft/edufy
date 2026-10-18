<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Files\HasAttachment;

/** A2.5: files capability is not available in the school service until pending:B3.1; every call throws before any SQL/IO. */
final class FilesHasAttachment implements HasAttachment
{
    public function hasAttachment(string $attachableType, string $attachableId): bool
    {
        throw new CapabilityUnavailable('school.files.has_attachment.hasAttachment', 'files', 'pending:school.files.has_attachment.hasAttachment');
    }
}
