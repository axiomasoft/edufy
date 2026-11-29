# Complaints, sanctions and appeals

A complaint about a teacher, a held piece of content and an appeal have different subjects. A school reviewer investigates a complaint about a person. A content reviewer decides the fate of a particular submission. A sanctioned person can challenge the sanction itself.

## Investigate a teacher complaint

1. The reporter identifies the school, the reported person and the reason. Moderation obtains current school facts to verify the teacher and the actor. A person outside the relevant staff population fails the teacher-target check.
2. A reviewer with current permission takes the open report into review. The reviewer can dismiss it, resolve it without a sanction or resolve it with a sanction.
3. Resolving with a sanction records both decisions together. If writing the sanction event fails, the report, sanction and audit changes roll back. A retry needs current authority. Changing the target, actor or scope invalidates earlier authorization.

Losing school reviewer permission takes effect on the next decision. An unavailable authority source also stops the action. A screening rejection on submitted content cannot automatically impose a sanction on a teacher. [Complaint decisions](https://github.com/axiomasoft/edufy/blob/main/modules/moderation/Moderation/src/Domain/Fsm/ComplaintMachine.php) · [Authority and rollback cases](https://github.com/axiomasoft/edufy/blob/main/modules/moderation/Moderation/tests/Feature/Boundary/SchoolAuthorityIoBoundaryTest.php) · [Prescreen rejection cases](https://github.com/axiomasoft/edufy/blob/main/modules/moderation/Moderation/tests/Feature/NoAutoEscalationTest.php)

## Apply the decision in the correct scope

A school reviewer can issue a school-scoped teaching suspension. A platform ban requires platform authority. Only the relevant school should apply a school-scoped restriction to its staff record. A sanction can subsequently expire or be revoked. The owner retains the issued and terminal decisions so another service can apply them in order and recognize a repeated delivery.

Moderation owns the sanction. Contingent owns its effect on staff membership. The school application catalog sets `school.contingent.sanction_events` to unavailable by default. The explicitly enabled delivery path handles a terminal event arriving out of order and preserves an independent manual ban. A successful Moderation decision therefore establishes the sanction record. Staff membership changes require delivery to the School consumer. [Sanction scope cases](https://github.com/axiomasoft/edufy/blob/main/modules/moderation/Moderation/tests/Feature/Fsm21SanctionTest.php) · [School delivery cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Contingent/tests/Feature/Boundary/SanctionOwnerDeliveryTest.php)

## Review an appeal

The sanctioned person submits an appeal linked to the sanction. The owner enforces one appeal per sanction. A platform moderator other than the original issuer takes it under review. Upholding keeps the sanction in force according to its own validity period. If the moderator overturns the original decision, Moderation records the appeal outcome and revokes the sanction in the same transaction. [Appeal policy](https://github.com/axiomasoft/edufy/blob/main/modules/moderation/Moderation/src/Domain/Fsm/Policies/SanctionsPolicy.php) · [Appeal cases](https://github.com/axiomasoft/edufy/blob/main/modules/moderation/Moderation/tests/Feature/Fsm21AppealTest.php)

## Decide a held submission

A human allow or reject decision binds the reviewer to the current object, school or platform authority and observed revision. If the source object changes between observation and decision, the reviewer needs a new observation. Reading the held snapshot and changing its decision require distinct grants.

The default held-review authority and object-observation adapters refuse the operation. A configured host must supply these facts before the decision can advance the stored verdict. This decision concerns the submitted object. Any personal sanction goes through the separate complaint or sanction workflow. [Human review and stale decision cases](https://github.com/axiomasoft/edufy/blob/main/modules/moderation/Moderation/tests/Feature/HeldReviewHumanDecisionTest.php)
