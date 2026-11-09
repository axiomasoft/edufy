<?php

declare(strict_types=1);

namespace Messenger\Application\Gate;

use Messenger\Application\Policies\AgeGate;
use Messenger\Application\Policies\ConnectionPolicyResolver;
use Messenger\Application\Ports\Identity\ParentRelationshipReader;
use Messenger\Application\Ports\Identity\StudentAgeReader;
use Messenger\Application\Ports\School\ClassTeachingReader;
use Messenger\Application\Ports\School\ClubLeadership;
use Messenger\Application\Ports\School\ClubMembershipReader;
use Messenger\Application\Ports\School\JournalStudentReader;
use Messenger\Application\Ports\School\SchoolClassReader;
use Messenger\Application\Ports\School\SchoolMembershipReader;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\GateDecision;
use Messenger\Contracts\GateDenyCode;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerHistoryResult;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Enums\MessagePermission;
use Messenger\Infrastructure\Composition\OwnerAdmission;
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
        private MessengerPort|false|null $driver = null,
        private ConnectionPolicyResolver|false|null $policies = null,
        private AgeGate|false|null $ageGate = null,
        private ParentRelationshipReader|false|null $parentLinks = null,
        private ClubLeadership|false|null $clubLeadership = null,
        private ClubMembershipReader|false|null $clubMembers = null,
        private StudentAgeReader|false|null $studentAge = null,
        private SchoolMembershipReader|false|null $memberships = null,
        private JournalStudentReader|false|null $students = null,
        private SchoolClassReader|false|null $classes = null,
        private ClassTeachingReader|false|null $classTeaching = null,
    ) {}

    public function authorizeConnection(GateConnectionContext $context): GateDecision
    {
        OwnerAdmission::require('community.application.gate.messengergate.authorizeConnection');
        $vettedClubLeaderToStudent = $context->actorRole === 'club_leader'
            && $context->targetRole === 'student'
            && $context->clubId !== null
            && OwnerAdmission::resolve($this->clubLeadership, ClubLeadership::class)->canLead(userId: $context->actorUserId, clubId: $context->clubId);

        if ($context->actorRole === 'club_leader' && $context->targetRole === 'student') {
            if (! $vettedClubLeaderToStudent) {
                return GateDecision::deny(code: GateDenyCode::ClubLeadershipUnapproved);
            }

            $permission = MessagePermission::OwnClubOnly;
        } else {
            $policyDecision = OwnerAdmission::resolve($this->policies, ConnectionPolicyResolver::class)->resolve(
                schoolId: $context->schoolId,
                actorRole: $context->actorRole,
                targetRole: $context->targetRole,
            );

            if (! $policyDecision->allowed) {
                return $policyDecision;
            }

            $permission = OwnerAdmission::resolve($this->policies, ConnectionPolicyResolver::class)->effectivePermission(
                schoolId: $context->schoolId,
                actorRole: $context->actorRole,
                targetRole: $context->targetRole,
            );

            if ($permission === null) {
                return GateDecision::deny(code: GateDenyCode::PolicyMissing);
            }
        }

        $ageDecision = OwnerAdmission::resolve($this->ageGate, AgeGate::class)->check(
            minTargetAge: OwnerAdmission::resolve($this->policies, ConnectionPolicyResolver::class)->minTargetAge(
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
            $confirmed = OwnerAdmission::resolve($this->parentLinks, ParentRelationshipReader::class)->childrenAmong(
                parentId: $context->actorUserId,
                studentIds: [$context->targetUserId],
            );

            if ($context->targetRole === 'student' && $confirmed === []) {
                return GateDecision::deny(code: GateDenyCode::ParentLinkUnconfirmed);
            }
        }

        if ($context->targetRole === 'parent' && $context->relatedStudentId !== null) {
            $parents = OwnerAdmission::resolve($this->parentLinks, ParentRelationshipReader::class)->parentsForStudents(studentIds: [$context->relatedStudentId]);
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

        return OwnerAdmission::resolve($this->driver, MessengerPort::class)->createChannel(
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

        return OwnerAdmission::resolve($this->driver, MessengerPort::class)->direct(
            firstUserId: $context->actorUserId,
            secondUserId: $peerUserId,
            schoolId: $context->schoolId,
        );
    }

    public function addMember(GateConnectionContext $context, MessengerChannelRef $channelRef): void
    {
        $this->assertAllowed(context: $context);
        OwnerAdmission::resolve($this->driver, MessengerPort::class)->addMember(channelRef: $channelRef, userId: $context->targetUserId);
    }

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void
    {
        OwnerAdmission::resolve($this->driver, MessengerPort::class)->removeMember(channelRef: $channelRef, userId: $userId);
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
        return OwnerAdmission::resolve($this->driver, MessengerPort::class)->send(
            channelRef: $channelRef,
            senderId: $senderId,
            body: $body,
            attachments: $attachments,
            clientMessageId: $clientMessageId,
        );
    }

    public function delete(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $scope): void
    {
        OwnerAdmission::resolve($this->driver, MessengerPort::class)->delete(channelRef: $channelRef, messageRef: $messageRef, scope: $scope);
    }

    public function hide(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $moderatorUserId): void
    {
        OwnerAdmission::resolve($this->driver, MessengerPort::class)->hide(channelRef: $channelRef, messageRef: $messageRef, moderatorUserId: $moderatorUserId);
    }

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        return OwnerAdmission::resolve($this->driver, MessengerPort::class)->history(channelRef: $channelRef, cursor: $cursor, limit: $limit);
    }

    public function reviewHistory(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        return OwnerAdmission::resolve($this->driver, MessengerPort::class)->reviewHistory(channelRef: $channelRef, cursor: $cursor, limit: $limit);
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
        OwnerAdmission::require('community.application.gate.messengergate.checkScope');
        if ($permission === MessagePermission::OwnClassOnly) {
            if ($context->classId === null || $context->targetRole !== 'student'
                || ! $this->actorLinkedToStudentClass(context: $context)) {
                return GateDecision::deny(code: GateDenyCode::OwnClassScope);
            }
        }

        if ($permission === MessagePermission::OwnClubOnly) {
            if ($context->clubId === null) {
                return GateDecision::deny(code: GateDenyCode::OwnClubScope);
            }
        }

        if ($context->targetRole === 'student' && in_array($context->actorRole, self::ADULT_ROLES, true)) {
            if (! OwnerAdmission::resolve($this->studentAge, StudentAgeReader::class)->ageBand(userId: $context->targetUserId)->isMinor()) {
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
        OwnerAdmission::require('community.application.gate.messengergate.hasLegitimateAdultChildRelationship');
        if ($context->actorRole === 'parent') {
            return OwnerAdmission::resolve($this->parentLinks, ParentRelationshipReader::class)->childrenAmong(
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
        OwnerAdmission::require('community.application.gate.messengergate.actorLinkedToStudentClass');
        if ($context->classId === null || $context->schoolId === null) {
            return false;
        }

        $class = OwnerAdmission::resolve($this->classes, SchoolClassReader::class)->get(classId: $context->classId, schoolId: $context->schoolId);

        if ($class === null || $class->schoolId !== $context->schoolId || ! $class->isActive) {
            return false;
        }

        if (! OwnerAdmission::resolve($this->students, JournalStudentReader::class)->enrolled(
            studentId: $context->targetUserId,
            date: now()->toDateString(),
            schoolId: $context->schoolId,
            classId: $context->classId,
        )) {
            return false;
        }

        if (OwnerAdmission::resolve($this->classTeaching, ClassTeachingReader::class)->teaches(userId: $context->actorUserId, classId: $context->classId, schoolId: $context->schoolId)) {
            return true;
        }

        $membership = OwnerAdmission::resolve($this->memberships, SchoolMembershipReader::class)->inSchool(userId: $context->actorUserId, schoolId: $context->schoolId);

        return in_array($context->classId, $membership->homeroomClassIds, true);
    }

    private function actorLinkedToStudentClub(GateConnectionContext $context): bool
    {
        OwnerAdmission::require('community.application.gate.messengergate.actorLinkedToStudentClub');
        if ($context->clubId === null || $context->schoolId === null) {
            return false;
        }

        if (! OwnerAdmission::resolve($this->clubMembers, ClubMembershipReader::class)->belongsToSchool(clubId: $context->clubId, schoolId: $context->schoolId)) {
            return false;
        }

        if (! OwnerAdmission::resolve($this->clubLeadership, ClubLeadership::class)->canLead(userId: $context->actorUserId, clubId: $context->clubId)) {
            return false;
        }

        return OwnerAdmission::resolve($this->clubMembers, ClubMembershipReader::class)->isActiveMember(studentId: $context->targetUserId, clubId: $context->clubId);
    }

    private function inferTargetRole(string $userId, string $fallback): string
    {
        unset($userId);

        return $fallback;
    }
}
