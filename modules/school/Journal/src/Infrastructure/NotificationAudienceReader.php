<?php

declare(strict_types=1);

namespace Journal\Infrastructure;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\NotificationAudienceReader as Reader;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\BehaviorNote;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\Mark;
use SchoolOrg\Contracts\ClassSubjectStudentReader;

final readonly class NotificationAudienceReader implements Reader
{
    public function __construct(private ClassSubjectStudentReader $students, private SettingsPort $settings, private TenantContext $tenant) {}

    public function parentVisibilityDueAt(string $visibility, string $entityId): ?DateTimeImmutable
    {
        [$model, $key] = match ($visibility) {
            'mark' => [Mark::class, 'jrn.parent_sees_marks_delay_hours'],
            'behavior' => [BehaviorNote::class, 'jrn.parent_sees_behavior_delay_hours'],
            default => throw new \LogicException('Неизвестная родительская поверхность.'),
        };
        $createdAt = $model::query()->whereKey($entityId)->value('created_at');
        if ($createdAt === null) {
            return null;
        }
        $schoolId = $this->tenant->key()->storedId() ?? throw new \LogicException('Journal audience требует школу.');
        $hours = $this->settings->resolve(key: $key, scopeIds: ['school' => $schoolId]);
        if (! is_int($hours) || $hours < 0) {
            throw new \LogicException('Неверная задержка родительской видимости.');
        }
        if ($createdAt instanceof \DateTimeInterface) {
            $createdAt = $createdAt->format(DATE_ATOM);
        }
        if (! is_string($createdAt)) {
            throw new \LogicException('Неверная дата Journal entity.');
        }

        $created = new DateTimeImmutable($createdAt);

        return $created->modify('+'.$hours.' hours');
    }

    public function studentsForLesson(string $sessionId): array
    {
        $session = ClassSession::query()->find($sessionId);

        return $session === null ? [] : $this->students->studentIds(classSubjectId: $session->class_subject_id);
    }

    public function studentsForAssignment(string $assignmentId): array
    {
        $assignment = Assignment::query()->find($assignmentId);
        if ($assignment === null) {
            return [];
        }

        if ($assignment->student_id !== null) {
            return [$assignment->student_id];
        }

        $classSubjectId = $assignment->class_subject_id;
        if ($classSubjectId === null) {
            return [];
        }

        return $this->students->studentIds(classSubjectId: $classSubjectId);
    }
}
