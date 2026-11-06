<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Current structural applicability only. No student membership/history or authority receipt. */
final readonly class ClassTermTeachingSnapshot
{
    public const VERSION = 'schoolorg.class-term-teaching.v1';

    public string $revision;

    public array $groups;

    public array $subjects;

    public function __construct(
        public ClassTermContext $context,
        array $groups,
        array $subjects,
        public string $observedAt,
        public string $fetchedAt,
    ) {
        usort($groups, fn ($a, $b) => strcmp($a['id'], $b['id']));
        usort($subjects, fn ($a, $b) => strcmp($a['id'], $b['id']));
        $this->groups = $groups;
        $this->subjects = $subjects;
        foreach ([...$groups, ...$subjects] as $row) {
            if ($row['school_id'] !== $context->selection->schoolId) {
                throw new SessionInventoryUnavailable('teaching_scope_mismatch');
            }
        }
        foreach ($groups as $group) {
            if ($group['class_id'] === $context->selection->classId && $group['academic_year_id'] !== $context->selection->academicYearId) {
                throw new SessionInventoryUnavailable('group_year_mismatch');
            }
        }
        $this->revision = self::VERSION.':'.hash('sha256', json_encode([
            'contract' => self::VERSION, 'scope' => $context->selection->ids(),
            'context_revision' => $context->revision, 'groups' => $groups, 'subjects' => $subjects,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Relevant audiences keyed by teaching UUID, including explicitly unresolved cross-class groups. */
    public function audiences(): array
    {
        $groups = array_column($this->groups, null, 'id');
        $result = [];
        foreach ($this->subjects as $subject) {
            $group = $groups[$subject['group_id']] ?? null;
            $kind = $subject['class_id'] === $this->context->selection->classId ? 'class' : null;
            if ($group !== null && $group['class_id'] === $this->context->selection->classId) {
                $kind = 'class_group';
            } elseif ($group !== null && $group['class_id'] === null && $group['academic_year_id'] === $this->context->selection->academicYearId) {
                $kind = 'unresolved_cross_class_group';
            }
            if ($kind !== null) {
                if (($subject['class_id'] === null) === ($subject['group_id'] === null)) {
                    throw new SessionInventoryUnavailable('teaching_audience_ambiguous');
                }
                $result[$subject['id']] = [...$subject, 'applicability' => $kind];
            }
        }

        return $result;
    }
}
