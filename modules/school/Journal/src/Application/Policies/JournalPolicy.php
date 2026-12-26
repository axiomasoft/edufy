<?php

declare(strict_types=1);

namespace Journal\Application\Policies;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Journal\Application\Ports\Identity\ParentRelationshipReader;
use Journal\Application\Ports\School\SchoolMembershipReader;
use Journal\Contracts\JournalException;
use Journal\Contracts\SubmissionPolicyPort;
use Journal\Domain\Models\ClassSession;
use SchoolOrg\Contracts\JournalSubjectData;
use SchoolOrg\Contracts\JournalSubjectReader;

/** Те же факты школьных ролей, которые P2.4 передаёт AzGuard; предметная граница проверяется при каждом вызове. */
final readonly class JournalPolicy implements SubmissionPolicyPort
{
    public function __construct(private TenantContext $tenant, private SchoolMembershipReader $memberships, private JournalSubjectReader $subjects, private ParentRelationshipReader $parents) {}

    public function subject(string $subjectId): JournalSubjectData
    {
        return $this->subjects->subjects(ids: [$subjectId])[$subjectId] ?? throw new JournalException('Преподавание недоступно в текущей школе.');
    }

    public function write(string $actorId, string $subjectId, ?string $plannedTeacherId = null): JournalSubjectData
    {
        $subject = $this->subject($subjectId);
        TenantKey::assertColumn($this->tenant, $subject->schoolId);
        $facts = $this->memberships->inSchool(userId: $actorId, schoolId: $subject->schoolId);
        if (array_intersect($facts->positions, ['admin', 'director']) !== []
            || in_array('teacher', $facts->positions, true) && $actorId === ($plannedTeacherId ?? $subject->teacherId)) {
            return $subject;
        }

        throw new JournalException('Запись разрешена учителю преподавания или администратору школы.');
    }

    public function writeSession(string $actorId, ClassSession $session): JournalSubjectData
    {
        $subjectId = $session->getAttribute('class_subject_id');
        $plannedTeacherId = $session->getAttribute('planned_teacher_id');

        if (! is_string($subjectId) || ($plannedTeacherId !== null && ! is_string($plannedTeacherId))) {
            throw new JournalException('Сеанс урока содержит недопустимые данные ответственности.');
        }

        return $this->write(actorId: $actorId, subjectId: $subjectId, plannedTeacherId: $plannedTeacherId);
    }

    public function dispute(string $actorId, string $studentId): void
    {
        if ($actorId === $studentId || $this->parents->childrenAmong(parentId: $actorId, studentIds: [$studentId]) !== []) {
            return;
        }

        throw new JournalException('Спор разрешён ученику или его родителю.');
    }
}
