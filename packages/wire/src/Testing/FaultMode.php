<?php

declare(strict_types=1);

namespace Edufy\Wire\Testing;

enum FaultMode: string
{
    case None = 'none';
    case Timeout = 'timeout';
    case Unavailable = 'unavailable';
    case Duplicate = 'duplicate';
    case Stale = 'stale';
    case Reject = 'reject';
    case SignatureMismatch = 'signature_mismatch';
}
