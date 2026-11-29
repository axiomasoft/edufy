# Tutoring and safety

An interactive session binds a student, a school, an initiating actor and a learning context. AiCore owns the session and its derived results. Identity supplies consent facts, School supplies membership facts, and Content owns published learning materials.

## Open a session

The start action checks the school scope, student membership and base consent, then resolves an active topic or a published course module. It selects a permitted media mode before creating the session. Voice processing has its own consent check. Biometric consent and the authority of the consenting actor constrain the maximum media mode.

When an AgenTools context contains a protected Content passage, `ContentPassageAccess` checks the host access policy and the passage manifest. It asks the owner for the exact section and material revision in the current actor and class context. A missing, withdrawn or changed passage fails that check. This matters when a prepared context is reused after its source changes.

## Close a session

1. The initiating actor requests closure. The state transition stores the end time, duration, operation ID and a snapshot of the session inputs.
2. `ai:sessions:process {schoolId}` examines up to 100 due closures. It can admit a durable run for a pending closure or finalize a queued closure whose result is known.
3. `ai:runs:work {schoolId}` processes the run independently. A subsequent closure pass can finalize its result. The public read checks the saved actor, result attestation and output safety.
4. Historical sessions with an unresolved initiator or conflicting task enter `operator_needed`. Replaying the close request preserves the recorded operation.

The knowledge map stores person-level learning aggregates. A topic or material reference identifies the source used for an update. Content continues to own the topic and the publication decision.

## Handle a crisis signal

A crisis report can proceed after an optional AI task fails. The delivery sequence has three independently observable outcomes.

| Stage | Owner and evidence |
| --- | --- |
| Detection recorded | AiCore writes the crisis row, binds it to the school and source event and enqueues the signal in the same transaction. The signal carries the student and crisis record IDs. A source transcript fragment, when present, stays on the owner row and is capped at 500 characters. |
| Parent inbox committed | Notifications obtains the current legal representatives from School and resolves their active in-app accounts through Identity. The mandatory crisis category bypasses ordinary delivery preferences. The owner commits the inbox records and emits `notifications.crisis.inbox_delivered`. A missing recipient, revoked contact or unavailable owner leaves an uncertain intent for a later delivery pass. |
| Receipt observed | AiCore matches the receipt to the school, student, crisis record and originating event. It records the first receipt ID and observation time. Duplicate receipts leave the first observation intact. The elapsed time measures delivery through receipt observation on AiCore's clock. |

A queued signal, an ordinary notification attempt and an old timestamp without its bound receipt cannot establish parent inbox delivery. The threshold comes from `ai.crisis_escalation_sla_minutes` for the school. Its fallback is five minutes. A missing bound receipt also triggers a breach result. Human review and reading the parent inbox are separate outcomes. [AI receipt handler](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Application/Crisis/ApplyCrisisInboxReceipt.php) · [Notifications delivery](https://github.com/axiomasoft/edufy/blob/main/modules/notifications/Notifications/src/Application/Crisis/DeliverCrisisInbox.php) · [SLA calculation](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Infrastructure/Crisis/CrisisSlaMetrics.php)

### Review and escalation boundaries

A reviewer needs current permission for the school object. The review action stores the reviewer, time, verdict and optional notes. Reading the event and reading the restricted fragment produce access audit entries. The tested audit payload omits the fragment. A caller's claimed director role does not grant access to another school's record.

Moderation also has a prescreen branch that can detect a possible crisis and request an AI report. The ordinary Moderation provider binds the reporter to an unavailable adapter. Configuring its AI detection parser supplies the parser only. The native parent inbox scenario starts with an AiCore report. The moderator's manual danger signal follows its own path to staff inboxes. [Moderation bindings](https://github.com/axiomasoft/edufy/blob/main/modules/moderation/Moderation/src/ModerationServiceProvider.php) · [Manual staff delivery](https://github.com/axiomasoft/edufy/blob/main/modules/notifications/Notifications/src/Application/Crisis/DeliverManualCrisisInbox.php)

## Check the behavior

`CrisisContourTest` exercises native inbox delivery, contact revocation, optional task failure and review permission. `SessionLifecycleTest` covers the session lifecycle. The offline `ai:eval:tutor` command evaluates the Socratic output guard against the JSON examples in `modules/ai/AiCore/resources/eval/tutor/`. It fails on an expectation mismatch or an empty fixture directory. This command measures guard behavior on fixed outputs.
