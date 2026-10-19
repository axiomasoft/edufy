<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Erasure;

use SchoolOrg\Application\Ports\Platform\LifecycleSchoolDirectory;
use SchoolOrg\Domain\Models\School;

final readonly class SchoolLifecycleDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        foreach (School::query()->select('id')->lazyById(chunkSize: 100) as $school) {
            /** @var string $schoolId */
            $schoolId = $school->getKey();
            yield $schoolId;
        }
    }
}
