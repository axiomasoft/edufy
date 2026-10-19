<?php

declare(strict_types=1);

namespace Social\Application\Resolvers;

use InvalidArgumentException;
use Social\Application\Ports\Identity\AccountFacts;
use Social\Application\Ports\Identity\SchoolMembershipReader;
use Social\Application\Ports\Identity\StudentAgeReader;
use Social\Domain\Enums\AgeBand;
use Social\Infrastructure\Composition\OwnerAdmission;

final readonly class ActorResolver
{
    /** @var list<string> */
    private const SERVICE_ACTOR_ROLES = ['admin', 'director', 'methodist'];

    public function __construct(
        private SchoolMembershipReader|false|null $memberships = null,
        private StudentAgeReader|false|null $studentAge = null,
    ) {}

    public function resolve(string $userId, ?string $schoolId = null, bool $asServiceActor = false): ResolvedActor
    {
        OwnerAdmission::require('community.application.resolvers.actorresolver.resolve');
        if (! app(AccountFacts::class)->exists($userId)) {
            throw new InvalidArgumentException('Actor user does not exist.');
        }

        if ($asServiceActor) {
            $this->assertServiceActorGrant(userId: $userId, schoolId: $schoolId);
        }

        return new ResolvedActor(
            userId: $userId,
            ageBand: $this->ageBand(userId: $userId),
            isServiceActor: $asServiceActor,
        );
    }

    public function assertNotAiAgent(string $actorRole): void
    {
        if ($actorRole === 'ai_agent') {
            throw new InvalidArgumentException('AI agents cannot act as social actors.');
        }
    }

    private function ageBand(string $userId): AgeBand
    {
        OwnerAdmission::require('community.application.resolvers.actorresolver.ageBand');

        return AgeBand::from(OwnerAdmission::resolve($this->studentAge, StudentAgeReader::class)->ageBand(userId: $userId)->value);
    }

    private function assertServiceActorGrant(string $userId, ?string $schoolId): void
    {
        OwnerAdmission::require('community.application.resolvers.actorresolver.assertServiceActorGrant');
        if ($schoolId === null) {
            throw new InvalidArgumentException('Service actor requires a school context.');
        }

        $membership = OwnerAdmission::resolve($this->memberships, SchoolMembershipReader::class)->inSchool(userId: $userId, schoolId: $schoolId);
        $allowed = array_intersect($membership->positions, self::SERVICE_ACTOR_ROLES);

        if ($allowed === []) {
            throw new InvalidArgumentException('User is not authorized to act as the school service actor.');
        }
    }
}
