<?php

declare(strict_types=1);

namespace Social\Application\Resolvers;

use Identity\Contracts\SchoolMembershipReader;
use Identity\Contracts\StudentAgeReader;
use Identity\Domain\Models\User;
use InvalidArgumentException;
use Social\Domain\Enums\AgeBand;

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
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.resolvers.actorresolver.resolve');
        if (! User::query()->whereKey($userId)->exists()) {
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
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.resolvers.actorresolver.ageBand');
        return AgeBand::from(\Social\Infrastructure\Composition\OwnerAdmission::resolve($this->studentAge, \Identity\Contracts\StudentAgeReader::class)->ageBand(userId: $userId)->value);
    }

    private function assertServiceActorGrant(string $userId, ?string $schoolId): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.resolvers.actorresolver.assertServiceActorGrant');
        if ($schoolId === null) {
            throw new InvalidArgumentException('Service actor requires a school context.');
        }

        $membership = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->memberships, \Identity\Contracts\SchoolMembershipReader::class)->inSchool(userId: $userId, schoolId: $schoolId);
        $allowed = array_intersect($membership->positions, self::SERVICE_ACTOR_ROLES);

        if ($allowed === []) {
            throw new InvalidArgumentException('User is not authorized to act as the school service actor.');
        }
    }
}
