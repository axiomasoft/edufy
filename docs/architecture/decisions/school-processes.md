# School process ownership

ADR-009 assigns class term reports, student characterizations and parent meeting preparation to SchoolOrg. They share the same school and class context, assigned staff, due dates, review and document versioning. The application services for all three processes live in `modules/school/SchoolOrg/src/Application/Processes/`. Government owns ministry reporting. AiCore retains custody of author-confirmed AI artifacts. A school approval records a distinct decision about a specific school document version.

## Class term attendance

SchoolOrg owns the selected class, academic term, report document and versions. Contingent supplies enrollment and membership intervals. Journal supplies the inventory of lesson sessions and the underlying attendance facts. These three modules live in the School service and communicate through local reader interfaces. SchoolOrg records the captured source bindings and revisions so that reviewers can identify the facts used for a version.

The version-one template counts eligible **student–session opportunities** for held compulsory sessions in the quarter. Present, late and remote count towards attendance. Absent and excused also count in the denominator. For 8 present, 1 late and 1 excused opportunity, attendance is 90.00%. A complete source set with zero eligible opportunities yields a not-applicable result. Incomplete inputs block an authoritative percentage.

The draft records source coverage, author assertions, AI inferences and governance state. The preview checks the end of the term in the school's timezone, metric completeness, assignment revision, author confirmation and accepted review. Unresolved corrections, unreviewed inferences or an expired preview also block approval. Approval applies to one immutable version. Reopening and export are separate actions with their own authorization checks.

## Current execution boundary

`AttendanceReportGovernanceService` implements assignment, version creation, confirmation, review, approval, reopening and reconciliation. The class-term readers have concrete adapters, including Journal's session inventory reader. The default SchoolOrg provider supplies unavailable implementations for the report authority and policy ports, process authority and policy ports, and authorized Files export. Owner tests exercise the domain rules with explicit evidence fixtures. A deployed school-facing workflow additionally requires the relevant live authority, policy and source admissions.
