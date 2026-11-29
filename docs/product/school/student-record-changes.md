# Changes to a student's school record

A student can have concurrent enrollment episodes at different schools. When a family requests leave, moves home or changes the form of education, start with the affected school and its active enrollment. Each decision has an effective date. The dated class and group records are also inputs to historical attendance reports.

## Move to a different class

A school administrator or secretary can initiate a transfer. For a parent request, Contingent checks two relationships. First it establishes parent membership at the named school. A child linked to the adult must have either an active class placement there or a school enrollment there with status `active` or `academic_leave`. It then asks Identity whether the adult is linked to the particular student named in the request. Membership derived from a sibling alone cannot authorize that student's transfer. [School membership reader](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/src/Infrastructure/SchoolMembershipEloquentReader.php) · [Transfer request policy](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/src/Domain/Fsm/Policies/CanManageSchoolTransition.php)

The request identifies the existing placement and the destination class. Staff at the same school approve and then execute it. The initiator or authorized staff can cancel a requested or approved transfer before execution.

Execution closes the old class placement, closes its active group memberships and creates the destination placement. Former group memberships keep their dates. The student can subsequently return to a group in a new episode. A cancelled transfer leaves both class rosters as they were. [Class transfer cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/tests/Feature/Transitions/ClassTransferTransitionTest.php)

## Grant leave, extend it or return

A school administrator or secretary grants leave against the school enrollment. The start date closes active class placements in that school and opens a leave episode. The school enrollment enters `academic_leave`. Staff can extend the planned end on that episode. Only one leave episode can be open for the enrollment.

Returning closes the leave on the actual return date, sets the school enrollment to `active` and opens a new placement in the specified class. If creating the placement or publishing the return fails, the transaction rolls back. A student's active placement in another school continues throughout. [Leave transitions](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/tests/Feature/Transitions/LeaveTransitionTest.php) · [Return and rollback cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/tests/Feature/Transitions/LeaveFormRegressionTest.php)

## Change the form of education

| Requested change | What the school records |
| --- | --- |
| Move between full-time, part-time and distance education | Staff update the form on the school enrollment. The current class placement keeps its identity. |
| Move to family education or self-education | An active school enrollment and a target class are required. The school closes regular class placement and opens placement for attestation. |
| Return from family education or self-education | The school closes the attestation placement, restores full-time education and opens the specified regular class placement. |

A student on academic leave cannot enter the alternative-form path to create an active attestation placement. The shared enrollment writer enforces this restriction even if a caller attempts to open the placement directly. [Education form cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/tests/Feature/Transitions/EducationFormTransitionTest.php) · [Form transition guards](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/src/Domain/Fsm/Guards/FormGuard.php)

## Decide the outcome of a school year

An administrator or secretary starts from the class enrollment for the year being closed. Contingent checks the school's maximum grade and the student's academic record. Ordinary promotion below the maximum grade requires the student to have cleared their academic debt. A rollover closes the outgoing class placement and opens its successor.

Open debt below the maximum grade can qualify for conditional promotion. The decision preserves the originating academic year, allowing the school to clear the condition after the debts are settled. Where debt expires, its recorded resolution determines whether to keep the student on an adapted or individual program or place them in a class for a repeated year. A teacher's individual mark alone cannot authorize that decision.

Graduation requires the maximum grade, cleared debt and admission to final attestation for the applicable level. It closes both the class placement and the school enrollment with the graduation basis. [Promotion rules](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/src/Domain/Fsm/Guards/PromotionGuard.php) · [Year-end workflow cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/tests/Integration/Transitions/PromotionTransitionTest.php)

## Withdraw, expel or record a relocation

For withdrawal or expulsion, the request identifies the student, school enrollment and proposed grounds. Staff review, approve and finalize it. A linked parent can initiate a withdrawal. Cancelling before finalization leaves the enrollment open. An active outbound school transfer blocks finalization, preventing two competing exit decisions. Finalization closes the selected school's episode and class placement. [Expulsion and withdrawal cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/tests/Feature/Transitions/ExpulsionTransitionTest.php)

Moving home requires a decision for each school where the student has an active episode. Authorized staff classify it as a school transfer, a change to remote education or no enrollment change. Classification writes an audit entry. Staff then execute the chosen [transfer](./enrollment.md) or form change through its own workflow. [Relocation cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/tests/Feature/Relocation/RelocationTransferTest.php)
