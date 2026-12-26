# Reports and oversight

The audience determines which records a report can include. A parent digest describes one child, a class report covers an academic period and a ministry report aggregates facts for schools in its jurisdiction.

## Explain a student's progress

Analytics derives the parent digest from Journal events and applies Journal's parent visibility decision. For example, if a school hides a disputed mark while staff review it, the digest also excludes that mark from the most recent visible assessment. Replaying an event preserves the same digest.

The Student application's assisted-process endpoint accepts a parent progress request with a specific student ID and validates the audience credential. It rejects client-supplied authority, private teacher-note and peer-ranking keys in the request. It forwards the upstream view to the client. The upstream service therefore owns the checks on the parent–child relationship and consent, and must limit the response to the authorized child's information.

The component tests use a synthetic relay with a list of linked students and a consent flag. That relay removes internal teacher notes, peer comparisons and other students' grades from its response. With the default unavailable relay, an otherwise valid authenticated request returns HTTP 503. The Analytics digest described above has its own Journal visibility checks. [Assisted-process controller](https://github.com/axiomasoft/edufy/blob/main/apps/student/src/Workspace/Core/AssistedProcessController.php) · [Parent progress fixture](https://github.com/axiomasoft/edufy/blob/main/apps/student/tests/Fixtures/SyntheticStudentAssistedProcessRelay.php)

## Prepare a school document

SchoolOrg can assign report work, track missing facts, send reminders and reassign work items. It also owns preparation of student characterizations and parent meetings. A characterization moves through drafting, review and approval before an authorized recipient can read it. The meeting process associates a meeting with an event, dispatches invitations and records approval of its protocol.

The attendance report uses the selected school's class, year and term. Calculation draws on dated enrollment and group membership, lesson sessions and Journal attendance. It binds a version to the source revisions used. Changes to the underlying records require reconciliation. Source access has independent authorization checks, some of which default to unavailable. A partial source observation cannot qualify a complete report.

The version workflow distinguishes author confirmation, review, a confirmable preview and school approval. Reopening an approved report is an explicit action. These decisions refer to a specific version so a replacement draft cannot inherit approval for earlier figures.

## Read government reports

Government maintains the history of school jurisdiction and ministry staff authority. It uses school facts for dashboards, daily reporting and annual reports. Authority depends on the ministry's relationship to the school. [Ministry appointments and reporting access](../services/ministry-oversight.md) traces that decision and explains when missing school facts block publication.

The aggregate filter hides counts below the configured minimum group size along with dependent rates. Where a published total would reveal the hidden count by subtraction, the filter also suppresses another segment. A suppressed value means the report withholds the result.

The school document services live in `modules/school/SchoolOrg/src/Application/Processes/` and `modules/school/SchoolOrg/src/Application/Reports/`. Parent digest examples live in `modules/school/Analytics/tests/Feature/ParentDigestTest.php`. Jurisdiction and suppression cases live in `modules/government/Government/tests/Feature/`.
