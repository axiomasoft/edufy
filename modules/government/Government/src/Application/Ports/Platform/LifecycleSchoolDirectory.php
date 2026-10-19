<?php

declare(strict_types=1);

namespace Government\Application\Ports\Platform;

/** Current acknowledged ids via platform.lifecycle_school_directory.school_ids; no historical membership metadata. */
interface LifecycleSchoolDirectory
{
    /** @return iterable<string> */
    public function schoolIds(): iterable;
}
