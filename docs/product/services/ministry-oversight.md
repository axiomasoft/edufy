# Ministry appointments and reporting access

Government grants a ministry official access for a defined period. A dashboard request then checks which ministry the official represents and whether the selected school falls within its jurisdiction. Membership, jurisdiction and the availability of reportable school facts can change independently.

## Establish the official's appointment

1. The candidate, or a currently authorized official in the same ministry, submits the application in platform context. It names the ministry and candidate, a future or current end date, a documentary reference and a basis such as an appointment order, power of attorney or employment. Submission alone grants no reporting access.
2. Prescreening can send the case to review, hold the current submission or return it for changes. The applicant can correct and resubmit or withdraw. A callback refers to the specific submission it reviewed.
3. A platform administrator other than the candidate reviews the evidence. The reviewer must confirm the documentary basis. Approval uses the current appointment policy to bound the requested period. A review note or caller-supplied assertion cannot replace an incomplete screening result.
4. Approval creates the ministry membership and records audit and event information together. Repeating the completed approval creates no second membership. Renewal closes the old membership and opens its successor. Revocation closes the membership associated with that verification, preserving the appointment history.

Current-role checks enforce expiry even before the scheduled expiry job records it. Documentary applicant authority and attachment staging have unavailable default adapters. A deployment needs the corresponding owner integrations to accept these documentary inputs. [Appointment policy](https://github.com/axiomasoft/edufy/blob/main/modules/government/Government/src/Domain/Fsm/Policies/MinistryVettingPolicy.php) · [Government service bindings](https://github.com/axiomasoft/edufy/blob/main/modules/government/Government/src/GovernmentServiceProvider.php)

## Approve a documentary application

For a documentary submission, Government validates who may submit for the candidate and stages the exact basis file through Files. A resubmission belongs to the candidate and the current basis revision. A stale resubmission cannot replace the file or ministry attached to a newer case. [Documentary submission cases](https://github.com/axiomasoft/edufy/blob/main/modules/government/Government/tests/Feature/Vetting/DocumentaryReviewerAdmissionTest.php)

Identity relays the signed-in reviewer's approval request. Government validates the principal for the intended audience, the platform administrator role, the ministry, the verification and its current basis revision. It requires the completed prescreen and a specific basis file. It then records an approval intent and obtains a prepared attachment from Files outside the local write transaction.

If Files times out, the operation can still be in progress. The reviewer can request approval status. A retry keeps the same operation identity and reconciles the existing preparation. Before committing, Government refreshes the reviewer authorization, the prescreen observation and the file revision. If the reviewer lost permission, the credential expired, the verdict changed or the file preparation is stale, the operation cannot create a membership. A successful transaction commits the prepared attachment, membership, verification, audit record and event together. [Reviewer authorization](https://github.com/axiomasoft/edufy/blob/main/modules/government/Government/src/Application/Vetting/ReviewerAdmission.php) · [Approval and recovery cases](https://github.com/axiomasoft/edufy/blob/main/modules/government/Government/tests/Feature/Vetting/ReviewerPreparationOwnerTest.php)

## Open a dashboard or export

A current official with the required permission selects a school in the ministry's jurisdiction. Government records the actor and scope in the audit trail before reading statistics. If that audit write fails, the statistics query does not run. An out-of-jurisdiction school exposes no aggregate result. The official's role does not authorize inspection of individual student, parent or staff records. Historical exports also respect the ministry associated with the source snapshot. [Ministry access cases](https://github.com/axiomasoft/edufy/blob/main/modules/government/Government/tests/Feature/MinistryAccessTest.php)

## Interpret an empty or unavailable report

Government receives versioned school facts. Its local reader checks the school, period, generation and source coverage needed by the selected report. It can serve complete local facts when School is temporarily unavailable. An absent source, an incomplete delivery and an explicitly delivered empty result have different meanings. Missing evidence cannot turn into a count of zero. Small-group and complementary suppression still apply to the result.

For a daily dashboard, the supplied coverage must include Journal, Contingent and SchoolOrg. Counts of enrolled students require Contingent and SchoolOrg. Report counts again require all three. Each source must attest completeness for the exact school, requested period and facts revision. A valid statement for a narrower period cannot satisfy the larger request. [Source coverage rules](https://github.com/axiomasoft/edufy/blob/main/modules/government/Government/src/Application/SchoolFacts/SchoolSourceCoverage.php)

Daily generation records the request before work begins and resumes from committed checkpoints after interruption. For annual publication a candidate is staged and reconciled before it becomes the official result. A changed jurisdiction or conflicting source basis can stop publication. The default annual source refuses generation before staging. Generating an official annual report requires a configured authoritative source. [Local report selection](https://github.com/axiomasoft/edufy/blob/main/modules/government/Government/tests/Feature/Boundary/GovernmentReportContourTest.php) · [Annual publication cases](https://github.com/axiomasoft/edufy/blob/main/modules/government/Government/tests/Feature/Reporting/AnnualReportHeadPublicationTest.php)
