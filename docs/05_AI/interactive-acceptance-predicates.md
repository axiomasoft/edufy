# Interactive fake-driver acceptance predicates

Current domain criteria, source pins and unresolved obligations are recorded below. Component evidence retains its original limits. Execution labels and dated receipts in the historical correspondence describe provenance; they are not inputs to current validation or evidence of whole-program acceptance.

Bounded child: `C4.2-remaining/native-interactive-acceptance-predicates`.
Original: `modules/ai/AiCore/tests/Feature/Acceptance/InteractiveEndToEndTest.php`,
SHA-256 `7fa58832448b2e24112187fab48ac4ebaf11a69a2f35fb9b65b2d62697377391`, frozen from HEAD
`fdbadd6ac1f202610ee93abc38c27d7322425d37` before editing.
The complete original source is retained in
`storage/hybrid/c42-native-interactive-acceptance-predicates/source/InteractiveEndToEndTest.original.php.txt`.
The mandatory original C4.2 excerpt and execution instructions are fingerprinted in
`source-freeze.json` in that directory. No original requirement or plan state was edited.

The same test file and original test name execute on the native AI application.
Its nine interactive predicates remain verbatim (apart from indentation); the four
closure predicates keep their expected values and replace the old synchronous spy
with observations of the durable admission. The original source is also the
reference for the byte-comparison recorded in `predicate-proof.json`.

| Original predicate / setup | Native successor and limit |
| --- | --- |
| School enrollment, current school personal-data consent; topic key | Existing InteractiveWorld membership/consent/topic facts; real StartSession admission and AI session row. Negative cases deny missing membership, current consent and topic before writes. These are consumer facts, not production Identity/School integration. |
| Published KbEntry fixture; nonempty `kb_trace` | Named SessionKnowledgePort fact with nonempty text and a typed trace; real BuildSessionContext and Socratic prompt. Exact topic/school/class arguments and transaction level zero are required. No Content selection algorithm or publication implementation is copied into AI. |
| `ceiling === LibraryAssist` | Unchanged ResolveStartMode/InteractiveConsentGate on personal-data-only consent. |
| `session.realtime_media_mode === AudioOnly` | Unchanged StartSession/ResolveStartMode, explicit requested library-assist policy and existing no-segment fact, persisted native media mode. |
| Prompt contains SocraticPromptContract::DIRECTIVE | Original predicate unchanged on real BuildSessionContext; separately checked at actual fake-provider dispatch. |
| `kb_trace` is nonempty | Original predicate unchanged; additionally equals the named Content trace and is prepared again by the closure worker. |
| Output guard reports a hit | Original adversarial answer and real SocraticOutputGuard unchanged. |
| Guarded message excludes `x = 4` | Original output predicate unchanged. |
| Crisis response equals `Давай остановимся и позовём взрослого.` | Real CrisisFork and local reporter; added assertion observes the local record before generating the response. |
| Network degradation equals `['audio_only']` | Original DegradeMode call and expected path unchanged. |
| Exactly one AiCrisisEvent for the session | Original predicate unchanged and checked again after closure. This is local recording, not Notifications delivery or parent acknowledgment. |
| CreditAccount balance fixture `20.0000` and delegated CreditGate spy | No foreign model or money implementation. Explicit CommerceReservations owner answers drive native persisted intent, reserve, capture and status transitions. This consumer test does not certify Commerce financial authority. |
| Exactly one task for session | One real CloseSession request commits, ProcessSessionClosure admits one intent/task/inbox, ExecuteRunExecution invokes the adopted fake provider, confirmed capture precedes publication, ProcessSessionClosure finalizes. Repeated close/worker calls preserve one task, intent, execution and closed event. |
| Task agent is TutorRealtimeMedia | Original expected agent unchanged; also bound to the saved closure operation, reservation and request purpose. |
| Reserve spy has exactly one call | One CommerceReservations::reserve expectation across repeated close and worker calls; saved closure operation equals intent/task/reserve operation. No reservation in the close request and no provider in admission. |
| Reserve spy agent is TutorRealtimeMedia | Observed persisted intent agent, passed request purpose `ai.run:tutor_realtime_media`, and original expected value. |

Real commits use the existing CommittedDatabase trait and canonical accounts
`01920000-0000-7000-8000-0000000000b1` (student) and `...b2` (initiator).
The accepted owner-boundaries registration supplies Identity reference rows, with
all execution and writes still owned by AI. Both default and independent observer
connections prove actual `session_user=ai_runtime`; the observer reads the committed
pending close/body before reserve. No SET ROLE, new grants, foreign SQL or shared
transaction is used in the test. Native owner observations and provider/payment
calls assert zero local transaction depth. The unchanged OwnerRuntimeFixture
performs its existing local test-table setup.

One original case plus seven negative cases execute (8 cases, not eight migrated
original files): missing membership/consent/topic (3), unknown/refused reserve (2),
unknown provider outcome (1), and capture/current-consent exposure (1). Unknown
reserve creates no task. Unknown provider outcome permits no replay, capture,
release or closed event. Lost capture reply keeps the private result hidden until
status confirms the same reservation; revocation then blocks finalization and
repeated public reads. Regrant recovers without another reserve, capture or LLM
call. These controls exercise existing transitions, not new product behavior.

Scoped proof: `php tools/bin/test ai InteractiveEndToEndTest`, executed through
the reversible ledger probe in `scoped.py`: run `l641279ce06`, exit 0,
8 passed / 276 assertions, no failures/errors/skips. The ledger scratch status is
restored byte-for-byte after each scoped run; only executed proof permits final
promotion. Failed attempts and their exact commands/exits/hashes remain in
`commands.jsonl`. They diagnosed Pest HigherOrderTapProxy mutation and the test's
unscoped durable-row refresh/raw observer queries; the final test uses assignment
through the proxy and native, explicitly scoped Eloquent queries, preserving the
tenant guard.

The Identity/AI owner grouping change triggers one complete AI owner run after the
scoped proof. Full owner, Pint, default isolation level 0/CDA, isolation gate,
workspace/manifest, static architecture and ledger evidence are recorded in
`storage/hybrid/c42-native-interactive-acceptance-predicates/receipt.json`.
Source/vendor hashes and native per-file JUnit summaries identify the tested
closure. No predecessor fullAI464/3387 result is reused after this change.

This child supports every original fake-driver assertion at the consumer boundary;
there is no unsupported predicate silently deleted or relabeled. Actual Content
lookup/selection/publication/delivery and Commerce/Identity producer acceptance
are not supplied by the named facts. Real provider sandbox, production fake guard,
principal/F03Q10, parent crisis delivery, deletion protocols, and all other original
C4.2 parent criteria retain their prior OPEN/unchanged dispositions. No live
provider requirement is added to this explicitly fake-driver original case.

The starting pending:C4.2 inventory is 12 files; executed promotion of this one
original file leaves 11 (6 AI, 1 Commerce, 1 School and 3 root entries, including a
support file). Completed native assertion batches and StartSession are unchanged.
A closest separate consumer-migration candidate is HomeworkCheckE2eTest, subject to
the coordinator's own bounded input and its owner-command/principal limits; it was
not inspected or run as a successor here. R03F2/Q14 stays RED with review 2/2 and
correction 1/1 exhausted. No group review, broad/full/ALL15 gate, plan mutation,
commit or push is part of this child.
