# Teaching and assessment

SchoolOrg defines the academic year, terms, buildings, rooms, classes, groups and subjects. Timetable turns the weekly plan into dated lesson candidates, taking the school calendar, substitutions and moves into account. Journal synchronizes lesson sessions and owns their academic record.

## Materialize the timetable

The school starts with a weekly class or group schedule. On a given date, a holiday or vacation removes planned sessions. A moved teaching day can use a different weekday’s grid. A move takes the planned session off its original day and places it on the destination day. A substitution can replace the teacher or room.

Timetable checks the resulting schedule for conflicts. Two changes cannot independently occupy the same effective slot. The school’s configured policy governs room overlaps. Journal preserves conducted and cancelled sessions when the plan is recalculated. [Timetable materialization cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Timetable/tests/Integration/Materialization/MaterializationTest.php) · [Effective schedule conflict cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Timetable/tests/Feature/Invariants/LessonChangeOverlapTest.php)

## Conduct a lesson

The dated session gives attendance and assessment a common reference. Teachers can record attendance, issue homework, review a student's submission and return it. A resubmission is a separate attempt at the assignment. Changing a recorded mark because of a correction preserves the identity of the original assessment.

A lesson can contain several assessments for the same student. Journal follows each chain of corrections to its current version. When a student or parent disputes a mark, the school policy determines its visibility to the parent during review. This also affects the parent digest.

## Correct attendance or a disputed mark

Journal can derive excused absences from a confirmed absence episode, using class or group membership on each lesson date. A later manual correction takes precedence over the earlier derived entry. Shortening or cancelling the episode revises its derived effects while preserving independently recorded attendance. Parents cannot mark attendance through the school writer. [Attendance cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Journal/tests/Feature/Attendance/AttendanceTest.php)

For a past lesson, Journal checks historical class membership and recognizes the effective substitute teacher. Each independent mark has its own correction chain. Resolving a parent's dispute leaves the recorded grade intact unless a separate correction is requested and recorded. Parent visibility also depends on the current relationship and configured publication delay. [Mark and dispute cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Journal/tests/Feature/Marks/JournalWorkflowTest.php)

## Review homework and record a further attempt

Issuing class or study-group homework creates one assignment submission per eligible recipient. Overdue assigned work can become late. A later submission retains that late timestamp. A manual return and its mark commit together, so a mark failure leaves the submission eligible for another review. A returned submission can lead to a second independently recorded attempt. [Homework cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Journal/tests/Feature/Homework/HomeworkWorkflowTest.php)

## Confirm an assessment

The AI homework-check workflow supports requesting a check, reviewing its result and confirming or rejecting it in Journal. The teacher's decision belongs to Journal. A prepared AI client also needs an authorized, configured connection before it can run a real check.

A human initiates term finalization. Journal applies the configured retake rule for the class and subject, records an explicit unavailable mark when there are no inputs and publishes the finalization event. The closed term retains the recorded result.

A student with outstanding academic debt can receive up to two recorded attempts. The second requires a failed or missed first attempt, a commission and its reference. The deadline calculation excludes the union of confirmed illness and academic leave periods. Graduation then reads the applicable final-attestation admission and debt status from the academic record. [Debt attempt rules](https://github.com/axiomasoft/edufy/blob/main/modules/school/Journal/src/Application/Attestation/RecordDebtAttempt.php) · [Year-end enrollment decisions](./student-record-changes.md)

For extracurricular sessions, the club roster determines who can receive an attendance mark. See [Staff verification and clubs](./clubs.md).

The schedule implementation lives in `modules/school/Timetable/src/Application/`. Journal's assessment cases live under `modules/school/Journal/tests/Feature/`.
