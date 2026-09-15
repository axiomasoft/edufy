<?php

declare(strict_types=1);

namespace Notifications\Application\Routing;

use Clubs\Contracts\ClubVettingAudienceReader;
use Identity\Contracts\AccountReader;
use Identity\Contracts\ParentRelationshipReader;
use Journal\Contracts\NotificationAudienceReader;
use Journal\Contracts\ParentVisibility;
use Platform\Contracts\EventEnvelopeData;

final readonly class ResolveRecipients
{
    public function __construct(
        private ParentRelationshipReader $parents,
        private NotificationAudienceReader $audience,
        private ParentVisibility $visibility,
        private ?ClubVettingAudienceReader $clubVetting = null,
        private ?AccountReader $accounts = null,
    ) {}

    /**
     * @param  array{category: string, audience: string, entity_field?: string, visibility?: string}  $route
     * @return list<string>
     */
    public function resolve(EventEnvelopeData $event, array $route): array
    {
        if ($route['audience'] === 'club_vetting') {
            $reader = $this->clubVetting ?? app(ClubVettingAudienceReader::class);
            $recipientIds = $reader->recipientIds(verificationId: $this->requiredPayload($event, 'verification_id'), status: $this->requiredPayload($event, 'status'), resolutionKind: isset($event->payload['resolution_kind']) ? $this->requiredPayload($event, 'resolution_kind') : null);
        } elseif ($route['audience'] === 'user') {
            $recipientIds = [$this->requiredPayload($event, 'user_id')];
        } else {
            $studentIds = match ($route['audience']) {
                'student' => [$this->requiredPayload($event, 'student_id')],
                'lesson' => $this->audience->studentsForLesson(sessionId: $this->requiredPayload($event, 'session_id')),
                'assignment' => $this->audience->studentsForAssignment(assignmentId: $this->requiredPayload($event, 'assignment_id')),
            };
            $recipientIds = $studentIds;
            $entityId = isset($route['entity_field']) ? $this->requiredPayload($event, $route['entity_field']) : null;

            foreach ($this->parents->parentsForStudents(studentIds: $studentIds) as $parentIds) {
                foreach ($parentIds as $parentId) {
                    if (! isset($route['visibility']) && $this->isVisibleToParent(route: $route, entityId: $entityId, parentId: $parentId, event: $event)) {
                        $recipientIds[] = $parentId;
                    }
                }
            }
        }

        return ($this->accounts ?? app(AccountReader::class))->notificationRecipientIds(userIds: array_values(array_unique($recipientIds)));
    }

    /** @param array{audience: string} $route
     * @return list<string>
     */
    public function potentialParentIds(EventEnvelopeData $event, array $route): array
    {
        if (in_array($route['audience'], ['user', 'club_vetting'], true)) {
            return [];
        }
        $studentIds = match ($route['audience']) {
            'student' => [$this->requiredPayload($event, 'student_id')],
            'lesson' => $this->audience->studentsForLesson(sessionId: $this->requiredPayload($event, 'session_id')),
            'assignment' => $this->audience->studentsForAssignment(assignmentId: $this->requiredPayload($event, 'assignment_id')),
        };

        return array_values(array_unique(array_merge(...array_values($this->parents->parentsForStudents(studentIds: $studentIds)))));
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
        return match ($route['visibility']) {
            'mark' => $this->visibility->marks(markIds: [$entityId], parentId: $parentId, at: now()->toDateTimeImmutable())[$entityId] ?? false,
            'behavior' => $this->visibility->behavior(noteIds: [$entityId], parentId: $parentId, at: now()->toDateTimeImmutable())[$entityId] ?? false,
        };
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
