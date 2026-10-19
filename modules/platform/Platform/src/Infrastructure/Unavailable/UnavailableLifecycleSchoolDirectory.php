<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Unavailable;

use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Infrastructure\Lifecycle\LocalLifecycleSchoolDirectory;

/** @deprecated The provider binds LocalLifecycleSchoolDirectory. Kept so older references resolve to the local list. */
final class UnavailableLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        return app(LocalLifecycleSchoolDirectory::class)->schoolIds();
    }
}
