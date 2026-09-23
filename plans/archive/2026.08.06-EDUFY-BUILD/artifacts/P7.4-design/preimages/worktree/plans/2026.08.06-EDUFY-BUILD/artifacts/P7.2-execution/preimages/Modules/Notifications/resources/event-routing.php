<?php

return [
    'contingent.enrollment.activated' => ['category' => 'enrollment', 'audience' => 'student'],
    'journal.lesson.amended' => ['category' => 'schedule', 'audience' => 'lesson'],
    'journal.lesson.cancelled' => ['category' => 'schedule', 'audience' => 'lesson'],
    'journal.mark.published' => ['category' => 'grades', 'audience' => 'student', 'entity_field' => 'mark_id', 'visibility' => 'mark'],
    'journal.mark.corrected' => ['category' => 'grades', 'audience' => 'student', 'entity_field' => 'mark_id', 'visibility' => 'mark'],
    'journal.dispute.resolved' => ['category' => 'grades', 'audience' => 'student', 'entity_field' => 'mark_id', 'visibility' => 'mark'],
    'journal.behavior.recorded' => ['category' => 'behavior', 'audience' => 'student', 'entity_field' => 'note_id', 'visibility' => 'behavior'],
    'journal.absence.marked' => ['category' => 'attendance', 'audience' => 'student'],
    'journal.homework.issued' => ['category' => 'homework', 'audience' => 'assignment'],
    'journal.homework.returned' => ['category' => 'homework', 'audience' => 'student'],
    'contingent.school_enrollment.closed' => ['category' => 'enrollment', 'audience' => 'student'],
    'contingent.school_enrollment.opened' => ['category' => 'enrollment', 'audience' => 'student'],
    'contingent.transfer.completed' => ['category' => 'enrollment', 'audience' => 'student'],
    'contingent.class_enrollment.reassigned' => ['category' => 'schedule', 'audience' => 'student'],
    'contingent.class_group_membership.changed' => ['category' => 'schedule', 'audience' => 'student'],
    'contingent.leave.granted' => ['category' => 'enrollment', 'audience' => 'student'],
    'contingent.leave.returned' => ['category' => 'enrollment', 'audience' => 'student'],
    'contingent.promotion.applied' => ['category' => 'enrollment', 'audience' => 'student'],
    'contingent.education_form.changed' => ['category' => 'enrollment', 'audience' => 'student'],
    'contingent.staff_verification.resolved' => ['category' => 'moderation', 'audience' => 'user'],
];
