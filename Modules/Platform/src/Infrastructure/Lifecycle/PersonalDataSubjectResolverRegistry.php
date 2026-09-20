<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Platform\Contracts\PersonalDataSubjectResolver;
use Platform\Contracts\PersonalDataSubjectResolvers;

final class PersonalDataSubjectResolverRegistry implements PersonalDataSubjectResolvers
{
    /** @var array<string, PersonalDataSubjectResolver> */
    private array $resolvers = [];

    public function register(PersonalDataSubjectResolver $resolver): void
    {
        $this->resolvers[$resolver->key()] = $resolver;
    }

    public function has(string $key): bool
    {
        return isset($this->resolvers[$key]);
    }
}
