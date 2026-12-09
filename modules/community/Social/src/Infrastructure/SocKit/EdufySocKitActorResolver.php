<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use DateTimeImmutable;
use Edufy\Runtime\Auth\PrincipalUser;
use Illuminate\Support\Facades\Auth;
use Social\Application\Ports\School\SchoolMembershipReader;
use Social\Application\Resolvers\ActorResolver;
use SocKit\Actors\Contracts\ActorContextResolver;
use SocKit\Actors\Contracts\TenantResolver;
use SocKit\Actors\Data\ActorContext;
use SocKit\Actors\Enums\ActorKind;
use SocKit\Actors\Enums\AgeBand;
use SocKit\Actors\Enums\ContextProvenance;
use SocKit\Actors\Exceptions\UnresolvedActorException;
use SocKit\Support\Data\ActorRef;

final class EdufySocKitActorResolver implements ActorContextResolver
{
    private ?string $relaySchool = null;

    public function __construct(private readonly TenantResolver $tenant, private readonly ActorResolver $actors) {}

    /** The scheduler owns the lifetime of the worker identity, including between generator yields. */
    public function relayHandles(string $school, iterable $surfaces): iterable
    {
        if (! app()->runningInConsole() || $this->relaySchool !== null) {
            throw new UnresolvedActorException('Relay context unavailable');
        }
        $this->relaySchool = $school;
        try {
            yield from $surfaces;
        } finally {
            $this->relaySchool = null;
        }
    }

    public function current(): ActorContext
    {
        $tenant = $this->tenant->current();
        if ($this->relaySchool === $tenant->id) {
            return new ActorContext(new ActorRef('service', 'community.relay'), ActorKind::Service, $tenant, AgeBand::Unknown, ContextProvenance::Worker);
        }
        SocKitWireBoundary::outsideTransaction();
        $user = Auth::guard('principal')->user();
        if (! $user instanceof PrincipalUser || $user->audience !== 'community'
            || ($user->scope['type'] ?? null) !== 'audience' || ($user->scope['owner'] ?? null) !== 'community'
            || ($user->scope['purpose'] ?? null) !== 'principal' || ($user->scope['id'] ?? null) !== null || new DateTimeImmutable($user->expiresAt) <= new DateTimeImmutable) {
            throw new UnresolvedActorException('A current community principal is required');
        }
        $ref = new ActorRef('account', $user->getAuthIdentifier());
        foreach (app(SchoolMembershipReader::class)->inSchool($ref->id, $tenant->id)->positions as $role) {
            $this->actors->assertNotAiAgent($role);
        }
        $resolved = $this->actors->resolve($ref->id, $tenant->id);
        $age = match ($resolved->ageBand->value) {
            'child', 'teen' => AgeBand::Minor,
            'adult' => AgeBand::Adult,
            default => AgeBand::Unknown,
        };

        return new ActorContext($ref, ActorKind::Person, $tenant, $age, ContextProvenance::Http, generation: (string) $user->principalRevision);
    }

    public function reResolve(ActorRef $actor, ContextProvenance $provenance): ActorContext
    {
        $this->actors->assertNotAiAgent($actor->type);
        $current = $this->current();
        if (! $current->sameActor($actor) || $current->provenance !== $provenance) {
            throw new UnresolvedActorException('Principal or provenance changed');
        }

        return $current;
    }
}
