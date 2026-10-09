<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Notifications\Application\Ports\Identity\CrisisStakeholderReader;
use Notifications\Application\Ports\Identity\ParentRelationshipReader;
use Notifications\Application\Ports\School\NotificationAudienceReader;
use Notifications\Application\Ports\School\ParentVisibility;
use Notifications\Application\ResolveCrisisRecipients;
use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Application\Routing\ResolveRecipients;
use Notifications\Contracts\NotificationCategory;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Tests\Support\ReadOnlySettings;

uses(RefreshDatabase::class);

it('NotificationRouting routes every currently emitted P2–P4 event through data', function (): void {
    $routes = require base_path('modules/notifications/Notifications/resources/event-routing.php');
    $registry = new EventRoutingRegistry(routes: $routes);

    foreach ([
        'contingent.enrollment.activated', 'journal.lesson.amended', 'journal.lesson.cancelled',
        'journal.mark.published', 'journal.mark.corrected', 'journal.dispute.resolved',
        'journal.behavior.recorded', 'journal.absence.marked', 'journal.homework.issued',
        'journal.homework.returned',
        'moderation.complaint.reported', 'moderation.sanction.issued', 'moderation.appeal.resolved',
    ] as $event) {
        expect(NotificationCategory::tryFrom($registry->routeFor(eventName: $event)['category']))->not->toBeNull();
    }
});

it('NotificationRouting does not directly read journal tables', function (): void {
    $source = implode('', array_map(static fn ($file): string => $file->getContents(), File::allFiles(base_path('modules/notifications/Notifications/src'))));

    expect($source)->not->toContain('jrn_');
});

it('NotificationRouting resolves its public-contract listener from the container', function (): void {
    expect(app(RouteDomainEventListener::class))->toBeInstanceOf(RouteDomainEventListener::class);
});

it('NotificationRouting includes a linked parent when the route has no entity visibility policy', function (): void {
    $student = User::factory()->create();
    $parent = User::factory()->create();
    $settings = new class extends ReadOnlySettings
    {
        public function resolve(string $key, array $scopeIds = []): mixed
        {
            return match ($key) {
                'ntf.crisis_recipient_roles' => ['legal_representative'],
                default => parent::resolve(key: $key, scopeIds: $scopeIds),
            };
        }
    };
    $recipients = new ResolveRecipients(
        parents: new class($parent->id) implements ParentRelationshipReader
        {
            public function __construct(private string $parentId) {}

            public function childrenAmong(string $parentId, array $studentIds): array
            {
                return [];
            }

            public function parentsForStudents(array $studentIds): array
            {
                return [$studentIds[0] => [$this->parentId]];
            }

            public function studentIdsForParent(string $parentId): array
            {
                return [];
            }

            public function linksParentToStudent(string $parentId, string $studentId): bool
            {
                return false;
            }
        },
        audience: new class implements NotificationAudienceReader
        {
            public function parentVisibilityDueAt(string $visibility, string $entityId): ?DateTimeImmutable
            {
                return null;
            }

            public function studentsForLesson(string $sessionId): array
            {
                return [];
            }

            public function studentsForAssignment(string $assignmentId): array
            {
                return [];
            }
        },
        visibility: new class implements ParentVisibility
        {
            public function marks(array $markIds, string $parentId, DateTimeImmutable $at): array
            {
                return [];
            }

            public function behavior(array $noteIds, string $parentId, DateTimeImmutable $at): array
            {
                return [];
            }
        },
        crisisRoles: new ResolveCrisisRecipients(settings: $settings),
        crisisStakeholders: new class($parent->id) implements CrisisStakeholderReader
        {
            public function __construct(private string $parentId) {}

            public function recipientUserIds(string $studentId, array $roles): array
            {
                return [$this->parentId];
            }
        },
    );
    $event = new EventEnvelopeData(
        eventId: '00000000-0000-4000-8000-000000000001', name: 'contingent.enrollment.activated', schemaVersion: 1,
        occurredAt: new DateTimeImmutable, schoolId: null, actor: ['type' => 'system', 'id' => null], payload: ['student_id' => $student->id],
    );

    expect($recipients->resolve(event: $event, route: ['category' => 'enrollment', 'audience' => 'student']))
        ->toContain($student->id, $parent->id);
});
