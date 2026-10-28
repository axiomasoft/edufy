<?php

declare(strict_types=1);

namespace Government\Application\Ports\Platform;

/** Current acknowledged ids; legacy school_ids by default, complete paged read with explicit local/testing approval. */
interface LifecycleSchoolDirectory
{
    /** @return iterable<string> */
    public function schoolIds(): iterable;
}
