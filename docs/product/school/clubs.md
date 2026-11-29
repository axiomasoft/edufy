# Staff verification and clubs

Contingent verifies staff for a particular school. Clubs verifies leadership for a particular club and records student membership separately. A verified teacher applying to lead a club still needs a decision about that club.

## Verify a school staff member

1. The applicant submits their materials. Contingent opens a `submitted` verification and keeps the new staff record inactive. A second open verification for the same school staff member is refused.
2. The system starts prescreening. An allow decision sends the application to `in_review`. A rejection of the materials sends it to `changes_requested`. The applicant can correct the materials and resubmit, or withdraw while the case is open.
3. A hold records the moderation case. A later resolution must match that case. An expired hold can move to human review with screening marked incomplete. A moderation owner that fails to answer stops the transition. An explicit response reporting an unconfigured screening provider can route the case to incomplete human review.
4. A reviewer with school vetting permission can request changes, reject or approve. Approval activates the school staff record. The applicant cannot approve their own application.

A fast-track submission can reuse the same applicant's approved verification from another school if the sanctions check permits it. It enters human review. The receiving school's reviewer still makes the decision.

## Verify a club leader

The candidate submits an application for their own club staff record. Prescreening can allow, hold or return the materials for correction. A response to a hold must match the current request and case. A response for an earlier submission cannot advance new materials.

Club reviews check the reviewer's authority for the relevant school or platform club, the applicant's identity and the current sanctions decision. An active sanction or unavailable sanction decision blocks ordinary approval. For fast-track reuse of a teacher verification, the source must belong to the same school. Both sanctions checks must pass before the application can enter review.

Leadership depends on the current staff membership and its approved verification for this club. An authorized moderator can revoke approval with a reason. This removes the leadership authority while preserving the membership record. Approving a verification cannot reactivate a membership that has already ended.

## Enroll a student in a club

| Action | Who can act | Result |
| --- | --- | --- |
| Request a place | A linked parent, or the student when self-enrollment is enabled | An active club accepts one pending request per student who has no open membership in it. |
| Approve a minor's request | A currently linked parent | When the club requires parent approval, a parent-originated request or the recorded approval of a linked parent satisfies this check. |
| Activate or reject | An authorized club leader | Activation changes `pending` to `active` after checking capacity, the club's status and the applicable approval. Rejection ends the request as `rejected`. |
| Withdraw or leave | The student or a linked parent | A pending withdrawal or departure from an active membership ends as `left`. |
| Remove | An authorized club leader | The pending or active membership ends as `removed`. |

When capacity is exhausted, the request stays pending. The leader can retry activation after a place opens. A new request after a terminal withdrawal creates a new membership record. Closing a student's school enrollment also allows the transfer process to close the sending school's club membership. See [Enrollment and transfers](./enrollment.md).

## Record attendance

The club leader can mark a planned session as held or cancelled. A cancelled session rejects attendance. For an eligible session, the marker chooses `present`, `absent`, `late` or `excused` and can add a comment. Clubs stores the human marker and one attendance record per session and student.

Attendance checks the student's membership for that session's time interval in the school timezone. A later enrollment cannot authorize a retrospective mark for an earlier session. The marker must be the club leader or an authorized administrator or director of the same school. Ordinary teaching authority in that school is insufficient.

These are school-service workflows. Membership depends on current settings and parent relationships, verification depends on moderation and reviewer authority, and attendance requires its own enabled capability. The state transitions live in `modules/school/Contingent/src/Domain/Fsm/VettingMachine.php` and `modules/school/Clubs/src/Domain/Fsm/`. The club's membership, vetting and attendance cases live in `modules/school/Clubs/tests/Feature/`.
