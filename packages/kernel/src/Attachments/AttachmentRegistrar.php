<?php

declare(strict_types=1);

namespace Edufy\Kernel\Attachments;

use Closure;

/** Callbacks belong to this process; this is not the Files authorization API. */
interface AttachmentRegistrar
{
    public function register(string $attachableType, Closure $visibility, ?Closure $archivePolicy = null, ?Closure $namedFileReferences = null): void;
}
