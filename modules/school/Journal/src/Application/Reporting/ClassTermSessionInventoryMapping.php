<?php

declare(strict_types=1);

namespace Journal\Application\Reporting;

use DateTimeImmutable;
use SchoolOrg\Contracts\ClassTermSessionInventory;
use SchoolOrg\Contracts\ClassTermTeachingSnapshot;
use SchoolOrg\Contracts\SessionInventoryUnavailable;

final class ClassTermSessionInventoryMapping
{
    public function map(ClassTermTeachingSnapshot $teaching, array $rows, string $observedAt, string $fetchedAt): ClassTermSessionInventory
    {
        $context = $teaching->context;
        $from = $context->facts['term']['starts_on'];
        $to = $context->facts['term']['ends_on'];
        if (new DateTimeImmutable($observedAt) > new DateTimeImmutable($fetchedAt)) {
            throw new SessionInventoryUnavailable('source_clock_order');
        }
        usort($rows, fn ($a, $b) => strcmp($a['id'], $b['id']));
        $audiences = $teaching->audiences();
        $groups = array_column($teaching->groups, null, 'id');
        $sessions = $unresolved = $seen = $slots = [];
        foreach ($rows as $row) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $row['date']);
            if ($row['school_id'] !== $context->selection->schoolId || $date === false || $date->format('Y-m-d') !== $row['date'] || $row['date'] < $from || $row['date'] > $to) {
                throw new SessionInventoryUnavailable('session_scope_or_date_mismatch');
            }
            if (isset($seen[$row['id']])) {
                throw new SessionInventoryUnavailable('duplicate_session');
            }
            $seen[$row['id']] = true;
            $audience = $audiences[$row['class_subject_id']] ?? null;
            $group = $groups[$row['group_id']] ?? null;
            $rowRelevant = $row['class_id'] === $context->selection->classId
                || ($group !== null && ($group['class_id'] === $context->selection->classId
                    || ($group['class_id'] === null && $group['academic_year_id'] === $context->selection->academicYearId)));
            if ($audience === null && ! $rowRelevant) {
                continue;
            }
            if ($audience === null || $audience['class_id'] !== $row['class_id'] || $audience['group_id'] !== $row['group_id']) {
                throw new SessionInventoryUnavailable('session_teaching_mismatch');
            }
            if (! in_array($row['status'], ['planned', 'held', 'cancelled'], true) || ! in_array($row['delivery_mode'], ['onsite', 'remote'], true)) {
                throw new SessionInventoryUnavailable('session_state_invalid');
            }
            $slot = $row['class_subject_id'].':'.$row['date'].':'.($row['period_id'] ?? '');
            if (isset($slots[$slot])) {
                throw new SessionInventoryUnavailable('ambiguous_session_slot');
            }
            $slots[$slot] = true;
            $projected = [...$row, 'applicability' => $audience['applicability']];
            if ($audience['applicability'] === 'unresolved_cross_class_group') {
                $unresolved[] = $projected;
            } else {
                $sessions[] = $projected;
            }
        }

        return new ClassTermSessionInventory($context->selection, $context->revision, $teaching->revision,
            $from, $to, $sessions, $unresolved, $rows, $observedAt, $fetchedAt);
    }
}
