<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use SchoolOrg\Contracts\LessonPackSubjectAuthorityPort;
use SchoolOrg\Contracts\LessonTeachingBindingObservation;
use SchoolOrg\Contracts\LessonTeachingBindingReader;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class LessonTeachingBindingEloquentReader implements LessonTeachingBindingReader
{
    public function __construct(
        private TenantContext $tenant,
        private LessonPackSubjectAuthorityPort $authority,
    ) {}

    public function read(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $expectedTeachingRevision = null,
    ): LessonTeachingBindingObservation {
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $lessonDate) !== 1) {
            throw new InvalidArgumentException('Lesson date must be an ISO local date YYYY-MM-DD.');
        }

        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Lesson teaching binding observation requires its own PostgreSQL transaction outside open locks.');
        }

        [$snapshot, $observedAt] = $db->transaction(function () use ($db, $schoolId, $learnerId, $classSubjectId, $lessonDate): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $observedRaw = (string) $db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at;
            $observedAt = (new DateTimeImmutable($observedRaw))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');

            $subject = ClassSubject::query()->useWritePdo()
                ->where('school_id', $schoolId)
                ->whereKey($classSubjectId)
                ->first();
            if ($subject === null) {
                return [null, $observedAt];
            }

            $discipline = Discipline::query()->useWritePdo()
                ->where('is_active', true)
                ->whereKey($subject->discipline_id)
                ->first();

            $group = null;
            $member = null;
            if ($subject->group_id !== null) {
                $group = ClassGroup::query()->useWritePdo()
                    ->where('school_id', $schoolId)
                    ->whereKey($subject->group_id)
                    ->first();
                $members = ClassGroupMember::query()->useWritePdo()
                    ->where('school_id', $schoolId)
                    ->where('group_id', $subject->group_id)
                    ->where('student_id', $learnerId)
                    ->where('joined_at', '<=', $lessonDate)
                    ->orderBy('id')
                    ->get();
                foreach ($members as $candidate) {
                    if ($candidate->left_at === null || $candidate->left_at->toDateString() > $lessonDate) {
                        $member = $candidate;
                        break;
                    }
                }
            }

            $classesById = SchoolClass::query()->useWritePdo()
                ->where('school_id', $schoolId)
                ->get()
                ->keyBy('id');

            return [[
                'subject' => $subject,
                'discipline' => $discipline,
                'group' => $group,
                'member' => $member,
                'classes_by_id' => $classesById,
            ], $observedAt];
        });

        if ($snapshot === null) {
            return new LessonTeachingBindingObservation(
                status: 'not_found',
                schoolId: $schoolId,
                learnerId: $learnerId,
                classSubjectId: $classSubjectId,
                disciplineId: null,
                classId: null,
                groupId: null,
                teacherId: null,
                aiEnabled: false,
                teachingRevision: hash('sha256', "not_found:{$schoolId}:{$classSubjectId}"),
                observedAt: $observedAt,
                reason: 'class_subject_not_found',
            );
        }

        /** @var ClassSubject $subject */
        $subject = $snapshot['subject'];
        /** @var Discipline|null $discipline */
        $discipline = $snapshot['discipline'];
        /** @var ClassGroup|null $group */
        $group = $snapshot['group'];
        /** @var ClassGroupMember|null $member */
        $member = $snapshot['member'];
        /** @var Collection<string, SchoolClass> $classesById */
        $classesById = $snapshot['classes_by_id'];
        $directClassId = $subject->class_id ?? $group?->class_id;
        /** @var SchoolClass|null $class */
        $class = $directClassId !== null ? $classesById->get($directClassId) : null;

        $auth = $this->authority->authorizeSubjectAudience(
            actorId: $actorId,
            learnerId: $learnerId,
            schoolId: $schoolId,
            classSubjectId: $classSubjectId,
            classId: $subject->class_id ?? $group?->class_id,
            groupId: $subject->group_id,
            lessonDate: $lessonDate,
        );

        if (! ($auth['allowed'] ?? false)) {
            return new LessonTeachingBindingObservation(
                status: 'denied',
                schoolId: $schoolId,
                learnerId: $learnerId,
                classSubjectId: $classSubjectId,
                disciplineId: $subject->discipline_id,
                classId: $subject->class_id ?? $group?->class_id,
                groupId: $subject->group_id,
                teacherId: $subject->teacher_id,
                aiEnabled: (bool) $subject->ai_enabled,
                teachingRevision: hash('sha256', "denied:{$schoolId}:{$classSubjectId}"),
                observedAt: $observedAt,
                reason: $auth['reason'] ?? 'subject_audience_denied',
            );
        }

        if ($discipline === null) {
            return new LessonTeachingBindingObservation(
                status: 'not_found',
                schoolId: $schoolId,
                learnerId: $learnerId,
                classSubjectId: $classSubjectId,
                disciplineId: null,
                classId: $subject->class_id,
                groupId: $subject->group_id,
                teacherId: $subject->teacher_id,
                aiEnabled: (bool) $subject->ai_enabled,
                teachingRevision: hash('sha256', "discipline_missing:{$schoolId}:{$classSubjectId}"),
                observedAt: $observedAt,
                reason: 'discipline_not_found',
            );
        }

        if (! $subject->ai_enabled) {
            return new LessonTeachingBindingObservation(
                status: 'denied',
                schoolId: $schoolId,
                learnerId: $learnerId,
                classSubjectId: $classSubjectId,
                disciplineId: $discipline->id,
                classId: $subject->class_id ?? $group?->class_id,
                groupId: $subject->group_id,
                teacherId: $subject->teacher_id,
                aiEnabled: false,
                teachingRevision: hash('sha256', "ai_disabled:{$schoolId}:{$classSubjectId}"),
                observedAt: $observedAt,
                reason: 'class_subject_ai_disabled',
            );
        }

        $resolvedClassId = $subject->class_id;
        $memberJoined = null;
        $memberLeft = null;

        if ($subject->group_id !== null) {
            if ($group === null || ! $group->is_active) {
                return new LessonTeachingBindingObservation(
                    status: 'denied',
                    schoolId: $schoolId,
                    learnerId: $learnerId,
                    classSubjectId: $classSubjectId,
                    disciplineId: $discipline->id,
                    classId: $group?->class_id,
                    groupId: $subject->group_id,
                    teacherId: $subject->teacher_id,
                    aiEnabled: true,
                    teachingRevision: hash('sha256', "group_inactive:{$schoolId}:{$subject->group_id}"),
                    observedAt: $observedAt,
                    reason: 'class_group_inactive',
                );
            }
            if ($member === null) {
                return new LessonTeachingBindingObservation(
                    status: 'denied',
                    schoolId: $schoolId,
                    learnerId: $learnerId,
                    classSubjectId: $classSubjectId,
                    disciplineId: $discipline->id,
                    classId: $group->class_id,
                    groupId: $subject->group_id,
                    teacherId: $subject->teacher_id,
                    aiEnabled: true,
                    teachingRevision: hash('sha256', "member_missing:{$schoolId}:{$subject->group_id}:{$learnerId}:{$lessonDate}"),
                    observedAt: $observedAt,
                    reason: 'group_membership_inactive_on_date',
                );
            }
            $memberJoined = $member->joined_at->toDateString();
            $memberLeft = $member->left_at?->toDateString();

            if ($group->class_id !== null) {
                $resolvedClassId = $group->class_id;
            } else {
                // Cross-class group (ClassGroup.class_id === null): must resolve to exactly one proven learner class_id, never first class.
                $candidateClasses = array_values(array_unique($auth['resolved_learner_class_ids'] ?? []));
                if (count($candidateClasses) !== 1) {
                    return new LessonTeachingBindingObservation(
                        status: 'conflict',
                        schoolId: $schoolId,
                        learnerId: $learnerId,
                        classSubjectId: $classSubjectId,
                        disciplineId: $discipline->id,
                        classId: null,
                        groupId: $subject->group_id,
                        teacherId: $subject->teacher_id,
                        aiEnabled: true,
                        teachingRevision: hash('sha256', 'cross_class_unresolved:'.json_encode($candidateClasses)),
                        observedAt: $observedAt,
                        reason: 'cross_class_group_learner_class_unresolved',
                    );
                }
                $resolvedClassId = $candidateClasses[0];
                $class = $classesById->get($resolvedClassId);
            }
        }

        if ($resolvedClassId === null || $class === null || ! $class->is_active) {
            return new LessonTeachingBindingObservation(
                status: 'denied',
                schoolId: $schoolId,
                learnerId: $learnerId,
                classSubjectId: $classSubjectId,
                disciplineId: $discipline->id,
                classId: $resolvedClassId,
                groupId: $subject->group_id,
                teacherId: $subject->teacher_id,
                aiEnabled: true,
                teachingRevision: hash('sha256', "class_inactive:{$schoolId}:{$resolvedClassId}"),
                observedAt: $observedAt,
                reason: 'learner_class_inactive_or_missing',
            );
        }

        $teachingRevision = hash('sha256', (string) json_encode([
            'school_id' => $schoolId,
            'learner_id' => $learnerId,
            'class_subject_id' => $subject->id,
            'discipline_id' => $discipline->id,
            'class_id' => $resolvedClassId,
            'group_id' => $subject->group_id,
            'teacher_id' => $subject->teacher_id,
            'ai_enabled' => (bool) $subject->ai_enabled,
            'member_joined_at' => $memberJoined,
            'member_left_at' => $memberLeft,
            'subject_updated_at' => (string) $subject->getRawOriginal('updated_at'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($expectedTeachingRevision !== null && ! hash_equals($expectedTeachingRevision, $teachingRevision)) {
            return new LessonTeachingBindingObservation(
                status: 'conflict',
                schoolId: $schoolId,
                learnerId: $learnerId,
                classSubjectId: $subject->id,
                disciplineId: $discipline->id,
                classId: $resolvedClassId,
                groupId: $subject->group_id,
                teacherId: $subject->teacher_id,
                aiEnabled: true,
                teachingRevision: $teachingRevision,
                observedAt: $observedAt,
                reason: 'teaching_revision_drift',
            );
        }

        return new LessonTeachingBindingObservation(
            status: 'available',
            schoolId: $schoolId,
            learnerId: $learnerId,
            classSubjectId: $subject->id,
            disciplineId: $discipline->id,
            classId: $resolvedClassId,
            groupId: $subject->group_id,
            teacherId: $subject->teacher_id,
            aiEnabled: true,
            teachingRevision: $teachingRevision,
            observedAt: $observedAt,
        );
    }
}
