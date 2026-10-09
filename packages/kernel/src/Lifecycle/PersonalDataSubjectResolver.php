<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

interface PersonalDataSubjectResolver
{
    public function key(): string;
}
