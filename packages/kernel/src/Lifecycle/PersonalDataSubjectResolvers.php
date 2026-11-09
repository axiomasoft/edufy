<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

interface PersonalDataSubjectResolvers
{
    public function register(PersonalDataSubjectResolver $resolver): void;

    public function has(string $key): bool;
}
