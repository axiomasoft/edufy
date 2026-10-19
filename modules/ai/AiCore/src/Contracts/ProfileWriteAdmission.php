<?php

declare(strict_types=1);

namespace AiCore\Contracts;

/** Observe current profile consent and erasure facts without performing a write. */
interface ProfileWriteAdmission
{
    public function assertProfileUpdatesAllowed(string $studentId, ?string $schoolId = null): void;
}
