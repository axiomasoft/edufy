<?php

declare(strict_types=1);

namespace Contingent\Presentation\Internal;

use Closure;
use Contingent\Contracts\AudienceContributionsPort;
use Edufy\Wire\Server\OperationRequest;
use LogicException;

/**
 * school.audience.resolve selectors that another module of the school service resolves. Contingent owns the operation and
 * this registry; the contributing module registers a resolver for its own selector from its provider, so Contingent never
 * depends on it. A selector without a contribution is unavailable (fail closed), never an empty audience.
 */
final class AudienceContributions implements AudienceContributionsPort
{
    /** @var array<string, Closure(OperationRequest, ?string): list<string>> */
    private array $resolvers = [];

    /** @param Closure(OperationRequest, ?string): list<string> $resolver Runs in the request tenant; receives the payload school (null = platform). */
    public function register(string $selector, Closure $resolver): void
    {
        if (isset($this->resolvers[$selector])) {
            throw new LogicException("school.audience.resolve selector {$selector} already has a contribution");
        }
        $this->resolvers[$selector] = $resolver;
    }

    /** @return Closure(OperationRequest, ?string): list<string>|null */
    public function for(string $selector): ?Closure
    {
        return $this->resolvers[$selector] ?? null;
    }
}
