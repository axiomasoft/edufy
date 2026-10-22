<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Read-only enumeration of the classes a user teaches in the explicit school context (same source as ClassTeachingReader). */
interface ClassTeachingEnumerator
{
    public function teachingClasses(string $userId): TeachingClassesData;
}
