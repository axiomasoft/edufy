# Agent runs and approval

AiCore owns an agent task, its input and output, and the history of its execution. Commerce owns entitlements and credit reservations. When a proposal leads to a grade, a publication or another domain record, the service that owns that record decides whether to apply it.

## Select the agent

AiCore registers the following definitions at application startup. The confirmation flag and side-effect category describe the agent contract. A deployment still needs its capability, entitlement and concrete execution dependencies. The agent seeder creates or updates database rows with a starting credit price of zero. Inspect the persisted price for a particular run.

| Agent code | Declared effect | Baseline autonomy | Confirmation required | Enabled by default |
| --- | --- | --- | --- | --- |
| `homework_check` | write | confirm | Yes | Yes |
| `lesson_summary` | draft | auto | No | Yes |
| `report_dictation` | write | confirm | Yes | Yes |
| `recommendations` | draft | auto | No | No |
| `moderation` | draft | auto | No | Yes |
| `crisis` | write | auto | No | Yes |
| `tutor` | read | auto | No | Yes |
| `tutor_realtime_media` | read | auto | No | Yes |
| `school_copilot` | read | assist | No | Yes |
| `content_script_writer` | draft | confirm | No | Yes |
| `content_video_gen` | write | confirm | No | Yes |
| `content_tts_gen` | write | confirm | No | Yes |
| `content_consistency_check` | read | confirm | No | Yes |
| `content_assembly` | write | confirm | No | Yes |

The school setting `ai.agent_autonomy.<code>` supplies the effective autonomy. The resolver orders the modes as `auto`, `confirm` and `assist`. A hard floor rejects a school setting below the declared mode. Both tutoring definitions use the tutor entitlement. [Agent definitions](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Infrastructure/Registry/AgentDefinitions.php) · [Effective autonomy](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Application/Registry/ResolveEffectiveAutonomy.php) · [Registry coverage tests](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/tests/Feature/Registry/AgentRegistryCoverageTest.php)

## Request a run

An internal caller submits `ai.runs.request` with a school, actor credential, operation identity and input. The owner verifies current authority, school membership, entitlement and applicable student consent. The agent catalog supplies the price. A caller-provided estimate cannot turn a paid run into a free one.

An exact replay can recover the existing task handle after a lost reply. The owner checks current access again and rejects attempts to adopt an operation with changed input or actor. For a paid run, the retained intent lets the owner query Commerce about an uncertain reservation before deciding how to proceed.

## Execute and settle

The request can return a queued task. `ai:runs:work {schoolId}` examines up to 100 durable executions for the specified school. A paid run has separate records for the intended reservation, provider execution and settlement. This distinction matters when a provider or Commerce acknowledges work after a timeout.

| Work | Component responsible |
| --- | --- |
| Execute admitted provider work | The school-scoped run worker claims the execution and records the result. An uncertain provider outcome requires reconciliation or operator handling. |
| Maintain a reservation during execution | `ai:runs:leases` checks the reservation with Commerce and maintains eligible leases within bounded renewal and recovery windows. |
| Resolve an uncertain financial outcome | `ai:runs:reconcile {schoolId}` reconciles reservation intents and payments without dispatching the provider again. |
| Retrieve a result or decision | Consumers use `ai.runs.read` and `ai.runs.decide` through the owner's wire contract and the applicable caller grants. |

The built-in LLM and voice driver managers recognize the explicitly configured `fake` driver for fixtures. Empty or unknown driver names raise errors, and production guards refuse fake providers. To assess an integration, trace the actual caller binding, granted capability and provider before claiming that generation is available.

For the behavior after lost acknowledgments, expired leases and interrupted capture, see [Paid execution and recovery](./paid-execution).

## Confirm a proposal

For agents with a confirmation floor, the registry rejects school settings that weaken the required level of human review. A task waiting for review has the status `awaiting_confirmation`. The initiating actor can accept or reject it. Acceptance checks current personal-data consent for a named student and verifies the payment condition. A rejection records its reason.

Proposal confirmation completes AI's part of the process. Journal authorizes and writes an official mark through its own command. In dictation, AiCore can store an author-confirmed teacher report in `tch_reports`. School approval is a separate SchoolOrg decision.

### Follow a homework decision into Journal

1. The teacher selects an `ai_checked` submission linked to the task and supplies the official mark value. Journal locks the submission, checks the teacher's current right to write to the subject, and requires an assigned grading scale.
2. Journal reads the pending proposal, requests confirmation, resolves the term and records a mark linked to the assignment, submission and AI task. It stores the teacher's feedback separately, returns the submission and checks that the original AI output is unchanged. The teacher's value may differ from the proposed mark.
3. A confirmed AiCore task can outlive a failed Journal transaction. For example, an injected mark insertion failure rolls back the local mark and submission updates after the AI owner has already answered. Inspect both owner records before reporting the submission as graded.
4. A teacher can reject the proposal with a reason. Journal preserves the AI feedback, clears the task link and leaves the work available for manual grading. Repeating the completed rejection checks current teacher authority and avoids another AI command.

These are two owner decisions. `NativeHomeworkAcceptanceTest` exercises Journal with controlled AI responses, including insertion failures, divergent terms and a later manual mark. `NativeHomeworkOwnerBoundaryTest` verifies that unavailable default AI ports refuse the confirm, reject and withdrawal paths before local effects. `ProposalBoundaryTest` separately verifies that revoking consent after a confirmation makes the task reader decline attestation. [Journal confirmation](https://github.com/axiomasoft/edufy/blob/main/modules/school/Journal/src/Application/Homework/ConfirmAiCheck.php) · [Journal acceptance cases](https://github.com/axiomasoft/edufy/blob/main/modules/school/Journal/tests/Feature/Homework/NativeHomeworkAcceptanceTest.php) · [AI proposal cases](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/tests/Feature/Run/ProposalBoundaryTest.php)

## Trace the implementation

In the repository, start with `modules/ai/AiCore/routes/internal.php`, the operation catalog under `contracts/ai/http/v1/` and `modules/ai/AiCore/src/Application/Run/`. For caller activation, inspect the caller's service provider and `contracts/ai/integration-readiness.md`. The run request, proposal boundary and lease recovery cases live in `modules/ai/AiCore/tests/Feature/`.
