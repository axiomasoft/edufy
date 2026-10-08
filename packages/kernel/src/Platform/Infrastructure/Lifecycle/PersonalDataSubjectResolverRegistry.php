<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Closure;
use LogicException;
use Platform\Contracts\PersonalDataSubjectResolver;
use Platform\Contracts\PersonalDataSubjectResolvers;

final class PersonalDataSubjectResolverRegistry implements PersonalDataSubjectResolvers
{
    /** @var array<string, PersonalDataSubjectResolver> */
    private array $resolvers = [];

    public function __construct(private readonly ?Closure $allowsClass = null) {}

    public function register(PersonalDataSubjectResolver $resolver): void
    {
        if ($this->allowsClass === null || ($this->allowsClass)($resolver::class) !== true) {
            throw new LogicException('Personal-data resolver must belong to the selected owner.');
        }
        $key = $resolver->key();
        if ($key === '' || isset($this->resolvers[$key])) {
            throw new LogicException('Personal-data resolver key must be nonempty and unique.');
        }
        $this->resolvers[$key] = $resolver;
    }

    public function has(string $key): bool
    {
        return isset($this->resolvers[$key]);
    }

    public function snapshot(): array
    {
        $result = array_map(static fn (PersonalDataSubjectResolver $resolver): string => $resolver::class, $this->resolvers);
        ksort($result);

        return $result;
    }
}
