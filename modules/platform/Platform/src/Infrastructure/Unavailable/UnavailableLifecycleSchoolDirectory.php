<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Platform\Contracts\LifecycleSchoolDirectory;

/**
 * Review F2c: the port is platform's own (Platform\Contracts); the school list comes from the school service over a contract
 * that platform does not consume yet — decision_needed, pending:B4.2. Fails closed before any SQL/IO, never an empty list.
 */
final class UnavailableLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        throw new CapabilityUnavailable('platform.lifecycle_school_directory.school_ids', 'platform', 'pending:B4.2');
    }
}
