<?php

declare(strict_types=1);

namespace Notifications\Application\Routing;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Application\Ports\Academy\ClubVettingAudienceReader;
use Notifications\Application\Ports\Identity\AccountReader;
use Notifications\Application\Ports\Identity\CrisisStakeholderReader;
use Notifications\Application\Ports\Identity\ParentRelationshipReader;
use Notifications\Application\Ports\Identity\SchoolMembershipReader;
use Notifications\Application\Ports\School\NotificationAudienceReader;
use Notifications\Application\Ports\School\ParentVisibility;
use Notifications\Application\ResolveCrisisRecipients;
use Edufy\Kernel\Events\EventEnvelopeData;

final readonly class ResolveRecipients
{
    public function __construct(
        private ParentRelationshipReader|false|null $parents = null,
        private NotificationAudienceReader|false|null $audience = null,
        private ParentVisibility|false|null $visibility = null,
        private ResolveCrisisRecipients|false|null $crisisRoles = null,
        private CrisisStakeholderReader|false|null $crisisStakeholders = null,
        private ClubVettingAudienceReader|false|null $clubVetting = null,
        private AccountReader|false|null $accounts = null,
        private SchoolMembershipReader|false|null $memberships = null,
    ) {}

    /**
     * @param  array{category: string, audience: string, entity_field?: string, visibility?: string}  $route
     * @return list<string>
     */
    public function resolve(EventEnvelopeData $event, array $route): array
    {
        NotificationsAdmission::require('notifications.recipients.resolve');
        if ($route['audience'] === 'club_vetting') {
            $reader = NotificationsAdmission::resolve($this->clubVetting, \Notifications\Application\Ports\Academy\ClubVettingAudienceReader::class);
            $recipientIds = $reader->recipientIds(verificationId: $this->requiredPayload($event, 'verification_id'), status: $this->requiredPayload($event, 'status'), resolutionKind: isset($event->payload['resolution_kind']) ? $this->requiredPayload($event, 'resolution_kind') : null);
        } elseif ($route['audience'] === 'crisis') {
            $recipientIds = NotificationsAdmission::resolve($this->crisisStakeholders, \Notifications\Application\Ports\Identity\CrisisStakeholderReader::class)->recipientUserIds(
                studentId: $this->requiredPayload($event, 'student_id'),
                roles: NotificationsAdmission::resolve($this->crisisRoles, \Notifications\Application\ResolveCrisisRecipients::class)->resolve(),
            );
        } elseif ($route['audience'] === 'user_if_present') {
            $userId = $event->payload['user_id'] ?? null;
            $recipientIds = is_string($userId) && $userId !== '' ? [$userId] : [];
        } elseif ($route['audience'] === 'user') {
            $recipientIds = [$this->requiredPayload($event, 'user_id')];
        } elseif ($route['audience'] === 'billing') {
            $recipientIds = $this->billingRecipientIds(event: $event);
        } elseif ($route['audience'] === 'school_admin') {
            $recipientIds = (NotificationsAdmission::resolve($this->memberships, \Notifications\Application\Ports\Identity\SchoolMembershipReader::class))->adminDirectorStaffUserIds();
        } elseif ($route['audience'] === 'enrollment_decision') {
            $recipientIds = $this->enrollmentDecisionRecipientIds(event: $event);
        } else {
            $studentIds = match ($route['audience']) {
                'student' => [$this->requiredPayload($event, 'student_id')],
                'lesson' => NotificationsAdmission::resolve($this->audience, \Notifications\Application\Ports\School\NotificationAudienceReader::class)->studentsForLesson(sessionId: $this->requiredPayload($event, 'session_id')),
                'assignment' => NotificationsAdmission::resolve($this->audience, \Notifications\Application\Ports\School\NotificationAudienceReader::class)->studentsForAssignment(assignmentId: $this->requiredPayload($event, 'assignment_id')),
                default => throw new \LogicException('Неизвестная аудитория уведомления.'),
            };
            $recipientIds = $studentIds;
            $entityId = isset($route['entity_field']) ? $this->requiredPayload($event, $route['entity_field']) : null;

            foreach (NotificationsAdmission::resolve($this->parents, \Notifications\Application\Ports\Identity\ParentRelationshipReader::class)->parentsForStudents(studentIds: $studentIds) as $parentIds) {
                foreach ($parentIds as $parentId) {
                    if (! isset($route['visibility']) && $this->isVisibleToParent(route: $route, entityId: $entityId, parentId: $parentId, event: $event)) {
                        $recipientIds[] = $parentId;
                    }
                }
            }
        }

        return (NotificationsAdmission::resolve($this->accounts, \Notifications\Application\Ports\Identity\AccountReader::class))->notificationRecipientIds(userIds: array_values(array_unique($recipientIds)));
    }

    /** @param array{audience: string} $route
     * @return list<string>
     */
    public function potentialParentIds(EventEnvelopeData $event, array $route): array
    {
        if (in_array($route['audience'], ['user', 'user_if_present', 'club_vetting', 'crisis', 'billing', 'school_admin', 'enrollment_decision'], true)) {
            return [];
        }
        NotificationsAdmission::require('notifications.recipients.school_audience');
        $studentIds = match ($route['audience']) {
            'student' => [$this->requiredPayload($event, 'student_id')],
            'lesson' => NotificationsAdmission::resolve($this->audience, \Notifications\Application\Ports\School\NotificationAudienceReader::class)->studentsForLesson(sessionId: $this->requiredPayload($event, 'session_id')),
            'assignment' => NotificationsAdmission::resolve($this->audience, \Notifications\Application\Ports\School\NotificationAudienceReader::class)->studentsForAssignment(assignmentId: $this->requiredPayload($event, 'assignment_id')),
            default => throw new \LogicException('Неизвестная аудитория уведомления.'),
        };

        return array_values(array_unique(array_merge(...array_values(NotificationsAdmission::resolve($this->parents, \Notifications\Application\Ports\Identity\ParentRelationshipReader::class)->parentsForStudents(studentIds: $studentIds)))));
    }

    /** @param array{category: string, audience: string, entity_field?: string, visibility?: string} $route */
    private function isVisibleToParent(array $route, ?string $entityId, string $parentId, EventEnvelopeData $event): bool
    {
        return match ($route['visibility'] ?? null) {
            null => true,
            default => $entityId === null ? false : $this->isEntityVisibleToParent(
                route: $route,
                entityId: $entityId,
                parentId: $parentId,
                event: $event,
            ),
        };
    }

    /** @param array{category: string, audience: string, entity_field?: string, visibility?: string} $route */
    private function isEntityVisibleToParent(array $route, string $entityId, string $parentId, EventEnvelopeData $event): bool
    {
        return match ($route['visibility'] ?? null) {
            'mark' => NotificationsAdmission::resolve($this->visibility, \Notifications\Application\Ports\School\ParentVisibility::class)->marks(markIds: [$entityId], parentId: $parentId, at: now()->toDateTimeImmutable())[$entityId] ?? false,
            'behavior' => NotificationsAdmission::resolve($this->visibility, \Notifications\Application\Ports\School\ParentVisibility::class)->behavior(noteIds: [$entityId], parentId: $parentId, at: now()->toDateTimeImmutable())[$entityId] ?? false,
            default => throw new \LogicException('Неизвестное правило видимости уведомления.'),
        };
    }

    /** @return list<string> */
    private function enrollmentDecisionRecipientIds(EventEnvelopeData $event): array
    {
        if (($event->payload['decision'] ?? null) === 'cancelled') {
            return (NotificationsAdmission::resolve($this->memberships, \Notifications\Application\Ports\Identity\SchoolMembershipReader::class))->adminDirectorStaffUserIds();
        }

        $userId = $event->payload['user_id'] ?? null;

        return is_string($userId) && $userId !== '' ? [$userId] : [];
    }

    /** @return list<string> */
    private function billingRecipientIds(EventEnvelopeData $event): array
    {
        $recipientIds = [];
        $initiatedBy = $event->payload['initiated_by'] ?? null;
        if (is_string($initiatedBy) && $initiatedBy !== '') {
            $recipientIds[] = $initiatedBy;
        }

        if ($recipientIds === []) {
            throw new \LogicException("Событие {$event->name} не содержит получателей billing-эскалации.");
        }

        return array_values(array_unique($recipientIds));
    }

    private function requiredPayload(EventEnvelopeData $event, string $key): string
    {
        $value = $event->payload[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw new \LogicException("Событие {$event->name} не содержит {$key}.");
        }

        return $value;
    }
}
