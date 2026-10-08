<?php

declare(strict_types=1);

namespace Messenger\Application\Gate;

use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubMembershipReader;
use Contingent\Contracts\JournalStudentReader;
use Identity\Contracts\ParentRelationshipReader;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Contracts\StudentAgeReader;
use Messenger\Application\Policies\AgeGate;
use Messenger\Application\Policies\ConnectionPolicyResolver;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\GateDecision;
use Messenger\Contracts\GateDenyCode;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerHistoryResult;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Enums\MessagePermission;
use SchoolOrg\Contracts\ClassTeachingReader;
use SchoolOrg\Contracts\SchoolClassReader;
use Throwable;

final readonly class MessengerGate
{
    /** @var list<string> */
    private const ADULT_ROLES = [
        'teacher',
        'homeroom',
        'parent',
        'admin',
        'director',
        'methodist',
        'club_leader',
        'marketplace_author',
        'ministry_staff',
        'platform_admin',
    ];

    public function __construct(
        private MessengerPort $driver,
        private ConnectionPolicyResolver $policies,
        private AgeGate $ageGate,
        private ParentRelationshipReader $parentLinks,
        private ClubLeadership $clubLeadership,
        private ClubMembershipReader $clubMembers,
        private StudentAgeReader $studentAge,
        private SchoolMembershipReader $memberships,
        private JournalStudentReader $students,
        private SchoolClassReader $classes,
        private ClassTeachingReader $classTeaching,
    ) {}

    public function authorizeConnection(GateConnectionContext $context): GateDecision
    {
        $vettedClubLeaderToStudent = $context->actorRole === 'club_leader'
            && $context->targetRole === 'student'
            && $context->clubId !== null
            && $this->clubLeadership->canLead(userId: $context->actorUserId, clubId: $context->clubId);

        if ($context->actorRole === 'club_leader' && $context->targetRole === 'student') {
            if (! $vettedClubLeaderToStudent) {
                return GateDecision::deny(code: GateDenyCode::ClubLeadershipUnapproved);
            }

            $permission = MessagePermission::OwnClubOnly;
        } else {
            $policyDecision = $this->policies->resolve(
                schoolId: $context->schoolId,
                actorRole: $context->actorRole,
                targetRole: $context->targetRole,
            );

            if (! $policyDecision->allowed) {
                return $policyDecision;
            }

            $permission = $this->policies->effectivePermission(
                schoolId: $context->schoolId,
                actorRole: $context->actorRole,
                targetRole: $context->targetRole,
            );

            if ($permission === null) {
                return GateDecision::deny(code: GateDenyCode::PolicyMissing);
            }
        }

        $ageDecision = $this->ageGate->check(
            minTargetAge: $this->policies->minTargetAge(
                schoolId: $context->schoolId,
                actorRole: $context->actorRole,
                targetRole: $context->targetRole,
            ),
            targetUserId: $context->targetUserId,
        );

        if (! $ageDecision->allowed) {
            return $ageDecision;
        }

        if ($context->actorRole === 'parent') {
            $confirmed = $this->parentLinks->childrenAmong(
                parentId: $context->actorUserId,
                studentIds: [$context->targetUserId],
            );

            if ($context->targetRole === 'student' && $confirmed === []) {
                return GateDecision::deny(code: GateDenyCode::ParentLinkUnconfirmed);
            }
        }

        if ($context->targetRole === 'parent' && $context->relatedStudentId !== null) {
            $parents = $this->parentLinks->parentsForStudents(studentIds: [$context->relatedStudentId]);
            $linkedParents = $parents[$context->relatedStudentId] ?? [];

            if (! in_array($context->targetUserId, $linkedParents, true)) {
                return GateDecision::deny(code: GateDenyCode::ParentLinkUnconfirmed);
            }
        }

        $scopeDecision = $this->checkScope(context: $context, permission: $permission);

        if (! $scopeDecision->allowed) {
            return $scopeDecision;
        }

        return GateDecision::allow();
    }

    /**
     * @param  list<string>  $memberUserIds
     */
    public function createChannel(
        GateConnectionContext $actorContext,
        ChannelKind $kind,
        array $memberUserIds,
        ?string $title = null,
        ?string $classId = null,
        ?string $classSubjectId = null,
        ?string $clubId = null,
    ): MessengerChannelRef {
        foreach ($memberUserIds as $memberUserId) {
            if ($memberUserId === $actorContext->actorUserId) {
                continue;
            }

            $this->assertAllowed(context: new GateConnectionContext(
                actorUserId: $actorContext->actorUserId,
                actorRole: $actorContext->actorRole,
                targetUserId: $memberUserId,
                targetRole: $this->inferTargetRole(userId: $memberUserId, fallback: 'student'),
                schoolId: $actorContext->schoolId,
                classId: $classId ?? $actorContext->classId,
                clubId: $clubId ?? $actorContext->clubId,
                channelKind: $kind,
            ));
        }

        return $this->driver->createChannel(
            kind: $kind,
            schoolId: $actorContext->schoolId,
            memberUserIds: $memberUserIds,
            title: $title,
            classId: $classId,
            classSubjectId: $classSubjectId,
            clubId: $clubId,
        );
    }

    public function direct(GateConnectionContext $context, string $peerUserId, string $peerRole): MessengerChannelRef
    {
        $this->assertAllowed(context: new GateConnectionContext(
            actorUserId: $context->actorUserId,
            actorRole: $context->actorRole,
            targetUserId: $peerUserId,
            targetRole: $peerRole,
            schoolId: $context->schoolId,
            classId: $context->classId,
            clubId: $context->clubId,
            channelKind: ChannelKind::Direct,
        ));

        return $this->driver->direct(
            firstUserId: $context->actorUserId,
            secondUserId: $peerUserId,
            schoolId: $context->schoolId,
        );
    }

    public function addMember(GateConnectionContext $context, MessengerChannelRef $channelRef): void
    {
        $this->assertAllowed(context: $context);
        $this->driver->addMember(channelRef: $channelRef, userId: $context->targetUserId);
    }

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void
    {
        $this->driver->removeMember(channelRef: $channelRef, userId: $userId);
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $attachments
     */
    public function send(
        MessengerChannelRef $channelRef,
        string $senderId,
        ?string $body = null,
        ?array $attachments = null,
        ?string $clientMessageId = null,
    ): MessengerMessageRef {
        return $this->driver->send(
            channelRef: $channelRef,
            senderId: $senderId,
            body: $body,
            attachments: $attachments,
            clientMessageId: $clientMessageId,
        );
    }

    public function delete(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $scope): void
    {
        $this->driver->delete(channelRef: $channelRef, messageRef: $messageRef, scope: $scope);
    }

    public function hide(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $moderatorUserId): void
    {
        $this->driver->hide(channelRef: $channelRef, messageRef: $messageRef, moderatorUserId: $moderatorUserId);
    }

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        return $this->driver->history(channelRef: $channelRef, cursor: $cursor, limit: $limit);
    }

    public function reviewHistory(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        return $this->driver->reviewHistory(channelRef: $channelRef, cursor: $cursor, limit: $limit);
    }

    private function assertAllowed(GateConnectionContext $context): void
    {
        $decision = $this->authorizeConnection(context: $context);

        if (! $decision->allowed) {
            throw new MessengerGateException(denyCode: $decision->denyCode ?? GateDenyCode::PolicyForbidden);
        }
    }

    private function checkScope(GateConnectionContext $context, MessagePermission $permission): GateDecision
    {
        if ($permission === MessagePermission::OwnClassOnly) {
            if ($context->classId === null || $context->targetRole !== 'student') {
                return GateDecision::deny(code: GateDenyCode::OwnClassScope);
            }
        }

        if ($permission === MessagePermission::OwnClubOnly) {
            if ($context->clubId === null) {
                return GateDecision::deny(code: GateDenyCode::OwnClubScope);
            }
        }

        if ($context->targetRole === 'student' && in_array($context->actorRole, self::ADULT_ROLES, true)) {
            if (! $this->studentAge->ageBand(userId: $context->targetUserId)->isMinor()) {
                return GateDecision::allow();
            }

            try {
                if ($this->hasLegitimateAdultChildRelationship(context: $context, permission: $permission)) {
                    return GateDecision::allow();
                }
            } catch (Throwable) {
                return GateDecision::deny(code: GateDenyCode::AdultStrangerChild);
            }

            return GateDecision::deny(code: GateDenyCode::AdultStrangerChild);
        }

        return GateDecision::allow();
    }

    private function hasLegitimateAdultChildRelationship(GateConnectionContext $context, MessagePermission $permission): bool
    {
        if ($context->actorRole === 'parent') {
            return $this->parentLinks->childrenAmong(
                parentId: $context->actorUserId,
                studentIds: [$context->targetUserId],
            ) !== [];
        }

        if (in_array($context->actorRole, ['teacher', 'homeroom'], true)) {
            return $this->actorLinkedToStudentClass(context: $context);
        }

        if ($context->actorRole === 'club_leader' && $permission === MessagePermission::OwnClubOnly) {
            return $this->actorLinkedToStudentClub(context: $context);
        }

        return false;
    }

    private function actorLinkedToStudentClass(GateConnectionContext $context): bool
    {
        if ($context->classId === null || $context->schoolId === null) {
            return false;
        }

        $class = $this->classes->get(classId: $context->classId);

        if ($class === null || $class->schoolId !== $context->schoolId) {
            return false;
        }

        if (! $this->students->enrolled(
            studentId: $context->targetUserId,
            date: now()->toDateString(),
            classId: $context->classId,
        )) {
            return false;
        }

        if ($this->classTeaching->teaches(userId: $context->actorUserId, classId: $context->classId)) {
            return true;
        }

        $membership = $this->memberships->inSchool(userId: $context->actorUserId, schoolId: $context->schoolId);

        return in_array($context->classId, $membership->homeroomClassIds, true);
    }

    private function actorLinkedToStudentClub(GateConnectionContext $context): bool
    {
        if ($context->clubId === null || $context->schoolId === null) {
            return false;
        }

        if (! $this->clubMembers->belongsToSchool(clubId: $context->clubId, schoolId: $context->schoolId)) {
            return false;
        }

        if (! $this->clubLeadership->canLead(userId: $context->actorUserId, clubId: $context->clubId)) {
            return false;
        }

        return $this->clubMembers->isActiveMember(studentId: $context->targetUserId, clubId: $context->clubId);
    }

    private function inferTargetRole(string $userId, string $fallback): string
    {
        unset($userId);

        return $fallback;
    }
}
