<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface PersonalDataSubjectResolvers
{
    public function register(PersonalDataSubjectResolver $resolver): void;

    public function has(string $key): bool;
}
