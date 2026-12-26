<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

/** Canonical outcome action for subject erasure handlers. */
enum ErasureAction: string
{
    case Tombstone = 'tombstone';
    case Anonymize = 'anonymize';
    case Deactivate = 'deactivate';
    case Retain = 'retain';
}
