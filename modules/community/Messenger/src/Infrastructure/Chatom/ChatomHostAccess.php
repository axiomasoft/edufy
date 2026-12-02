<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\ListMembers;
use Chatom\Spaces\Data\SpaceId;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\Auth\PrincipalUser;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Messenger\Application\Gate\GateConnectionContext;
use Messenger\Application\Gate\MessengerGate;
use Messenger\Application\Ports\Identity\ParentRelationshipReader;
use Messenger\Application\Ports\School\ClassStudentReader;
use Messenger\Application\Ports\School\ClassTeachingReader;
use Messenger\Application\Ports\School\ClubLeadership;
use Messenger\Application\Ports\School\ClubMembershipReader;
use Messenger\Application\Ports\School\JournalStudentReader;
use Messenger\Application\Ports\School\SchoolClassReader;
use Messenger\Application\Ports\School\SchoolMembershipReader;
use Messenger\Application\Ports\Transcript\AuthenticatedChannelAccess;
use Messenger\Application\Ports\Transcript\TranscriptMemberAccess;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository;

/** Current host authority. No Identity ORM, inferred principal or worker-local grant cache. */
final readonly class ChatomHostAccess implements AuthenticatedChannelAccess
{
    public function __construct(private TenantContext $tenant, private SchoolMembershipReader $memberships,
        private SchoolClassReader $classes, private ClassTeachingReader $teaching,
        private JournalStudentReader $students,
        private ClubLeadership $leaders, private ClubMembershipReader $clubs,
        private MessengerGate $gate, private ChannelMetaStoreRepository $metadata,
        private ClassStudentReader $classStudents, private ParentRelationshipReader $parentLinks) {}

    public function accountId(): string
    {
        return $this->actor()->id;
    }

    public function actor(): ActorRef
    {
        $principal = Auth::guard('principal')->user();
        $scope = $this->tenant->key();

        if (! in_array($scope->type, ['school', 'platform'], true)
            || ! $principal instanceof PrincipalUser || $principal->audience !== 'community'
            || $principal->scope === null || $principal->scope['type'] !== 'audience'
            || $principal->scope['owner'] !== 'community' || $principal->scope['id'] !== null
            || new DateTimeImmutable($principal->expiresAt) <= new DateTimeImmutable) {
            throw new AuthorizationException('MESSENGER_PRINCIPAL_REQUIRED');
        }

        return ActorRef::of('account', $principal->getAuthIdentifier());
    }

    public function channel(MessengerChannelRef $reference): ChannelMeta
    {
        $actor = $this->actor();
        $meta = $this->metadata->findByChatomRef($reference->ref);

        if (! $meta instanceof ChannelMeta) {
            throw new AuthorizationException('MESSENGER_CHANNEL_UNAVAILABLE');
        }
        TenantKey::assertColumn($this->tenant, $meta->school_id);
        $roles = $this->roles($actor->id, $meta->school_id);
        if ($meta->kind === ChannelKind::ClassChannel) {
            $this->classAudience($actor->id, $meta->school_id, $meta->class_id, $roles);
        }

        if ($meta->kind === ChannelKind::Club) {
            $this->clubMember($actor->id, $meta->club_id, $meta->school_id);
        }

        return $meta;
    }

    /** The caller must authenticate the account with Identity; this method grants no request principal. */
    public function viewer(MessengerChannelRef $reference, string $accountId): ChannelMeta
    {
        $principals = app(PrincipalDirectory::class);

        if (! $principals instanceof HttpPrincipalDirectory) {
            throw new CapabilityUnavailable('community.chatom.files_display', 'identity', 'owning_principals_required');
        }
        $principals->assertWritableAccount($accountId);
        $meta = $this->metadata->findByChatomRef($reference->ref);

        if (! $meta instanceof ChannelMeta) {
            throw new AuthorizationException('MESSENGER_CHANNEL_UNAVAILABLE');
        }
        TenantKey::assertColumn($this->tenant, $meta->school_id);
        $roles = $this->roles($accountId, $meta->school_id);
        if ($meta->kind === ChannelKind::ClassChannel) {
            $this->classAudience($accountId, $meta->school_id, $meta->class_id, $roles);
        }

        if ($meta->kind === ChannelKind::Club) {
            $this->clubMember($accountId, $meta->club_id, $meta->school_id);
        }
        $space = SpaceId::from('default');
        $channel = ChannelId::from($reference->ref);
        $actor = ActorRef::of(type: 'account', id: $accountId);

        if (! app(ChannelAccess::class)->view(space: $space, channel: $channel, actor: $actor)) {
            throw new AuthorizationException('MESSENGER_CHANNEL_UNAVAILABLE');
        }
        $members = app(Members::class)->list(new ListMembers(channel: $channel, space: $space, limit: 51));

        if ($members->hasMore() || count($members->items) > 50) {
            throw new AuthorizationException('MESSENGER_ROSTER_LIMIT');
        }
        foreach ($members->items as $member) {
            if ($this->transcriptMember($meta, $reference, $actor, $member->actor)) {
                continue;
            }
            if ($member->actor->type !== 'account') {
                throw new CapabilityUnavailable('community.chatom.assistant_authority', 'ai', 'assistant_host_contract_pending');
            }

            if ($member->actor->id !== $accountId) {
                $this->connection($accountId, $member->actor->id, $meta->school_id, $meta->kind, $meta->class_id, $meta->club_id);
            }
        }

        return $meta;
    }

    /** An assistant identity is visible only inside its current explicitly bound private transcript. */
    public function transcriptMember(ChannelMeta $meta, MessengerChannelRef $channel, ActorRef $viewer, ActorRef $member): bool
    {
        if ($viewer->type !== 'account' || $member->type !== 'agentools' || ! app()->bound(TranscriptMemberAccess::class)) {
            return false;
        }

        return app(TranscriptMemberAccess::class)->allows($meta, $channel, $viewer->id, $member->id);
    }

    /** @param list<string> $members */
    public function create(ChannelKind $kind, ?string $school, array $members, ?string $class, ?string $club): ActorRef
    {
        $actor = $this->actor();
        TenantKey::assertColumn($this->tenant, $school);

        if ($members === [] || count($members) > 50 || ! in_array($actor->id, $members, true)
            || count(array_unique($members)) !== count($members)) {
            throw new AuthorizationException('MESSENGER_ROSTER_INVALID');
        }
        $roles = $this->roles($actor->id, $school);

        if (in_array($kind, [ChannelKind::ClassChannel, ChannelKind::Subject, ChannelKind::Announcement], true)) {
            if (in_array($kind, [ChannelKind::ClassChannel, ChannelKind::Subject], true) && $class === null) {
                throw new AuthorizationException('MESSENGER_CLASS_REQUIRED');
            }

            if ($school === null || array_intersect($roles, ['teacher', 'homeroom', 'admin', 'director']) === []) {
                throw new AuthorizationException('MESSENGER_SCHOOL_MANAGER_REQUIRED');
            }

            if ($class !== null) {
                $record = $this->classes->get($class, $school);

                if ($record === null || ! $record->isActive
                    || (array_intersect($roles, ['admin', 'director']) === [] && ! $this->teaching->teaches($actor->id, $class, $school))) {
                    throw new AuthorizationException('MESSENGER_CLASS_UNAVAILABLE');
                }
            }
        }

        if ($kind === ChannelKind::Club) {
            if ($club === null || $school === null || ! $this->clubs->belongsToSchool($club, $school)
                || ! $this->leaders->canLead($actor->id, $club)) {
                throw new AuthorizationException('MESSENGER_CLUB_LEADER_REQUIRED');
            }
        }
        foreach ($members as $member) {
            if ($member !== $actor->id) {
                if ($kind === ChannelKind::ClassChannel) {
                    $this->classAdmission($actor->id, $school, $class, $member);
                }
                $this->connection($actor->id, $member, $school, $kind, $class, $club);
            }
        }

        return $actor;
    }

    public function connect(ChannelMeta $meta, string $target): void
    {
        $this->connection($this->actor()->id, $target, $meta->school_id, $meta->kind, $meta->class_id, $meta->club_id);
    }

    /** Class roster authority is independent of the adult-child conversation gate. */
    public function admit(ChannelMeta $meta, string $target): void
    {
        if ($meta->kind === ChannelKind::ClassChannel) {
            $this->classAdmission($this->actor()->id, $meta->school_id, $meta->class_id, $target);
        }
        $this->connect($meta, $target);
    }

    private function classAdmission(string $actor, ?string $school, ?string $class, string $target): void
    {
        $roles = $this->roles($actor, $school);

        if ($school === null || $class === null
            || array_intersect($roles, ['teacher', 'homeroom', 'admin', 'director']) === []) {
            throw new AuthorizationException('MESSENGER_SCHOOL_MANAGER_REQUIRED');
        }
        $record = $this->classes->get($class, $school);

        if ($record === null || $record->schoolId !== $school || ! $record->isActive
            || (array_intersect($roles, ['admin', 'director']) === [] && ! $this->teaching->teaches($actor, $class, $school))) {
            throw new AuthorizationException('MESSENGER_CLASS_UNAVAILABLE');
        }

        $this->classAudience($target, $school, $class, $this->roles($target, $school));
    }

    /** A native membership never replaces current class authority, including for a parent observer. */
    private function classAudience(string $account, ?string $school, ?string $class, array $roles): void
    {
        if ($school === null || $class === null) {
            throw new AuthorizationException('MESSENGER_CLASS_REQUIRED');
        }
        $record = $this->classes->get($class, $school);
        if ($record === null || $record->schoolId !== $school || ! $record->isActive) {
            throw new AuthorizationException('MESSENGER_CLASS_UNAVAILABLE');
        }
        if (array_intersect($roles, ['admin', 'director']) !== []
            || (in_array('student', $roles, true) && $this->students->enrolled($account, now()->toDateString(), $school, $class))
            || (in_array('teacher', $roles, true) && $this->teaching->teaches($account, $class, $school))
            || (in_array('homeroom', $roles, true) && in_array($class, $this->memberships->inSchool($account, $school)->homeroomClassIds, true))) {
            return;
        }
        if (in_array('parent', $roles, true)) {
            $students = $this->classStudents->studentIds($class, $school);
            if ($students !== [] && $this->parentLinks->childrenAmong($account, $students) !== []) {
                return;
            }
        }

        throw new AuthorizationException('MESSENGER_CLASS_AUDIENCE_REQUIRED');
    }

    private function connection(string $actor, string $target, ?string $school, ChannelKind $kind, ?string $class, ?string $club): void
    {
        $actorRoles = $this->roles($actor, $school);
        $targetRoles = $this->roles($target, $school);

        if ($kind === ChannelKind::Club) {
            if ($club !== null && $this->leaders->canLead($actor, $club)) {
                $actorRoles[] = 'club_leader';
            }
            $this->clubMember($target, $club, $school);
        }
        foreach ($actorRoles as $actorRole) {
            foreach ($targetRoles as $targetRole) {
                $decision = $this->gate->authorizeConnection(new GateConnectionContext($actor, $actorRole, $target, $targetRole,
                    $school, $class, $club, channelKind: $kind));

                if ($decision->allowed) {
                    return;
                }
            }
        }

        throw new AuthorizationException('MESSENGER_CONNECTION_DENIED');
    }

    /** @return list<string> */
    private function roles(string $actor, ?string $school): array
    {
        if ($school === null) {
            // Platform policy must explicitly grant this common role; null is not an administrator grant.
            return ['user'];
        }
        $facts = $this->memberships->inSchool($actor, $school);

        if (! $facts->hasMembership()) {
            throw new AuthorizationException('MESSENGER_SCHOOL_MEMBERSHIP_REQUIRED');
        }

        return array_values(array_unique([...($facts->student ? ['student'] : []), ...($facts->parent ? ['parent'] : []),
            ...$facts->positions, ...($facts->homeroomClassIds !== [] ? ['homeroom'] : [])]));
    }

    private function clubMember(string $actor, ?string $club, ?string $school): void
    {
        if ($club === null || $school === null || ! $this->clubs->belongsToSchool($club, $school)
            || (! $this->leaders->canLead($actor, $club) && ! $this->clubs->isActiveMember($actor, $club))) {
            throw new AuthorizationException('MESSENGER_CLUB_MEMBERSHIP_REQUIRED');
        }
    }
}
