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
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.application.gate.messengergate.authorizeConnection');
        $vettedClubLeaderToStudent = $context->actorRole === 'club_leader'
            && $context->targetRole === 'student'
            && $context->clubId !== null
            && \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->clubLeadership, \Clubs\Contracts\ClubLeadership::class)->canLead(userId: $context->actorUserId, clubId: $context->clubId);

        if ($context->actorRole === 'club_leader' && $context->targetRole === 'student') {
            if (! $vettedClubLeaderToStudent) {
                return GateDecision::deny(code: GateDenyCode::ClubLeadershipUnapproved);
            }

            $permission = MessagePermission::OwnClubOnly;
        } else {
            $policyDecision = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->policies, \Messenger\Application\Policies\ConnectionPolicyResolver::class)->resolve(
                schoolId: $context->schoolId,
                actorRole: $context->actorRole,
                targetRole: $context->targetRole,
            );

            if (! $policyDecision->allowed) {
                return $policyDecision;
            }

            $permission = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->policies, \Messenger\Application\Policies\ConnectionPolicyResolver::class)->effectivePermission(
                schoolId: $context->schoolId,
                actorRole: $context->actorRole,
                targetRole: $context->targetRole,
            );

            if ($permission === null) {
                return GateDecision::deny(code: GateDenyCode::PolicyMissing);
            }
        }

        $ageDecision = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->ageGate, \Messenger\Application\Policies\AgeGate::class)->check(
            minTargetAge: \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->policies, \Messenger\Application\Policies\ConnectionPolicyResolver::class)->minTargetAge(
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
            $confirmed = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->parentLinks, \Identity\Contracts\ParentRelationshipReader::class)->childrenAmong(
                parentId: $context->actorUserId,
                studentIds: [$context->targetUserId],
            );

            if ($context->targetRole === 'student' && $confirmed === []) {
                return GateDecision::deny(code: GateDenyCode::ParentLinkUnconfirmed);
            }
        }

        if ($context->targetRole === 'parent' && $context->relatedStudentId !== null) {
            $parents = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->parentLinks, \Identity\Contracts\ParentRelationshipReader::class)->parentsForStudents(studentIds: [$context->relatedStudentId]);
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

        return \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->driver, \Messenger\Contracts\MessengerPort::class)->createChannel(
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

        return \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->driver, \Messenger\Contracts\MessengerPort::class)->direct(
            firstUserId: $context->actorUserId,
            secondUserId: $peerUserId,
            schoolId: $context->schoolId,
        );
    }

    public function addMember(GateConnectionContext $context, MessengerChannelRef $channelRef): void
    {
        $this->assertAllowed(context: $context);
        \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->driver, \Messenger\Contracts\MessengerPort::class)->addMember(channelRef: $channelRef, userId: $context->targetUserId);
    }

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->driver, \Messenger\Contracts\MessengerPort::class)->removeMember(channelRef: $channelRef, userId: $userId);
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
        return \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->driver, \Messenger\Contracts\MessengerPort::class)->send(
            channelRef: $channelRef,
            senderId: $senderId,
            body: $body,
            attachments: $attachments,
            clientMessageId: $clientMessageId,
        );
    }

    public function delete(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $scope): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->driver, \Messenger\Contracts\MessengerPort::class)->delete(channelRef: $channelRef, messageRef: $messageRef, scope: $scope);
    }

    public function hide(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $moderatorUserId): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->driver, \Messenger\Contracts\MessengerPort::class)->hide(channelRef: $channelRef, messageRef: $messageRef, moderatorUserId: $moderatorUserId);
    }

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        return \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->driver, \Messenger\Contracts\MessengerPort::class)->history(channelRef: $channelRef, cursor: $cursor, limit: $limit);
    }

    public function reviewHistory(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        return \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->driver, \Messenger\Contracts\MessengerPort::class)->reviewHistory(channelRef: $channelRef, cursor: $cursor, limit: $limit);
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
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.application.gate.messengergate.checkScope');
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
            if (! \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->studentAge, \Identity\Contracts\StudentAgeReader::class)->ageBand(userId: $context->targetUserId)->isMinor()) {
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
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.application.gate.messengergate.hasLegitimateAdultChildRelationship');
        if ($context->actorRole === 'parent') {
            return \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->parentLinks, \Identity\Contracts\ParentRelationshipReader::class)->childrenAmong(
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
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.application.gate.messengergate.actorLinkedToStudentClass');
        if ($context->classId === null || $context->schoolId === null) {
            return false;
        }

        $class = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->classes, \SchoolOrg\Contracts\SchoolClassReader::class)->get(classId: $context->classId);

        if ($class === null || $class->schoolId !== $context->schoolId) {
            return false;
        }

        if (! \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->students, \Contingent\Contracts\JournalStudentReader::class)->enrolled(
            studentId: $context->targetUserId,
            date: now()->toDateString(),
            classId: $context->classId,
        )) {
            return false;
        }

        if (\Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->classTeaching, \SchoolOrg\Contracts\ClassTeachingReader::class)->teaches(userId: $context->actorUserId, classId: $context->classId)) {
            return true;
        }

        $membership = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->memberships, \Identity\Contracts\SchoolMembershipReader::class)->inSchool(userId: $context->actorUserId, schoolId: $context->schoolId);

        return in_array($context->classId, $membership->homeroomClassIds, true);
    }

    private function actorLinkedToStudentClub(GateConnectionContext $context): bool
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.application.gate.messengergate.actorLinkedToStudentClub');
        if ($context->clubId === null || $context->schoolId === null) {
            return false;
        }

        if (! \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->clubMembers, \Clubs\Contracts\ClubMembershipReader::class)->belongsToSchool(clubId: $context->clubId, schoolId: $context->schoolId)) {
            return false;
        }

        if (! \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->clubLeadership, \Clubs\Contracts\ClubLeadership::class)->canLead(userId: $context->actorUserId, clubId: $context->clubId)) {
            return false;
        }

        return \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->clubMembers, \Clubs\Contracts\ClubMembershipReader::class)->isActiveMember(studentId: $context->targetUserId, clubId: $context->clubId);
    }

    private function inferTargetRole(string $userId, string $fallback): string
    {
        unset($userId);

        return $fallback;
    }
}
