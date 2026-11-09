# Crisis delivery predicates

Current domain criteria, source pins and unresolved obligations are recorded below. Component evidence retains its original limits. Execution labels and dated receipts in the historical correspondence describe provenance; they are not inputs to current validation or evidence of whole-program acceptance.

This bounded migration preserves the original root crisis sources and maps their
assertions to current owner-native execution. The prescreen-origin chain remains
OPEN. None of the three root ledger paths is promoted; effective `pending:C4.2`
stays **11 → 11**. C4.2/C/D remain OPEN.

The [machine-readable trace](crisis-delivery-predicates.json) contains the
full declaration/helper bodies, source and expression hashes, dataset arguments,
successor bodies, exact canonical reports and unresolved criteria. Full source
copies, commands, input hashes and installed-package correspondence are under
`storage/hybrid/c42-native-root-crisis-predicates/`.

## Preserved inventory

`tests/Feature/Crisis/CrisisForkTest.php` has two declarations/two cases;
`CrisisIndependenceTest.php` has four declarations/six cases, including the named
allow/hold/reject dataset. Together these contain ten assertion statements and
twelve predicate expressions (eighteen after dataset expansion).
`support.php` has seven helper functions, preserved with their imports. The
historical `tests/Feature/AiCore/Lifecycle/support.php` dependency no longer
exists; its current owning AI helper is separately frozen. No root app is run.

| Original declaration | Executed independent successor | Remaining original criterion |
| --- | --- | --- |
| O1: creates one crisis event and one crisis notification when prescreen allows risky content | M1 preserves allow → published and one reporter call; A1 persists the local factual crisis/signal; C1/N1 prove separate native inbox custody | P1–P3: original prescreen → AI event → Notifications chain |
| O2: persists factual prescreen source types in ai_crisis_events | M2 preserves messaging/held-message/social-post mapping and `post-ref-42`; A1 persists all three factual types as `ai_runtime` | P1–P3: factual event must originate from the actual prescreen boundary |
| O3: creates crisis events for allow hold and reject verdicts independently | M1 executes all three original verdict/state pairs; A1/C1/N1 prove independent owner effects | P1–P3 for each verdict, including its exact one-event and crisis-inbox assertions |
| O4: keeps delivery when crisis fork fails and emits an alert event | M3 preserves allow → published, one saved `ModerationCrisisForkFailed` alert and one warning; also covers hold/reject | Complete local equivalent. “Delivery” here is the original main verdict assertion; this case asserts no remote Notifications delivery |
| O5: rejects crisis transition to awaiting_confirmation through the FSM | F1 executes the exact crisis/running/confirm_required=false edge, high-risk payload and guard exception | Complete AI-local equivalent |
| O6: does not fork when prescreen output has no crisis risk label | M4 executes allow with no risk and forbids crisis runner/task-reader/parser/reporter calls | P1–P3: original foreign `AiCrisisEvent::count() == 0` is retained OPEN; no foreign SQL is introduced |

These are two complete owner-local declaration equivalents and four declarations
with remaining origin predicates, not six closed cross-owner scenarios. Original
files and assertions remain byte-for-byte unchanged.

## Fresh execution

All commands use the canonical host runner, serially. Exact commands, exits and
output hashes are in `commands.json` and `evidence-index.json` in the evidence
directory. Per-file counts come from canonical JUnit summaries.

| Run | Scope | Passed | Assertions |
| --- | --- | ---: | ---: |
| `lc38f827441` | New Moderation local verdict/source/failure/no-risk predicates | 10 | 134 |
| `lc190d32305` | AI CrisisInboxReceiptTest and CrisisContourTest | 21 | 160 |
| `le64e91626d` | Existing Moderation crisis IO and frozen missing-student cases | 2 | 18 |
| `l9d9000ef37` | Exact existing AI crisis FSM guard | 1 | 2 |
| `l6327eccde8` | Existing Notifications native inbox/receipt cases | 12 | 99 |
| **Distinct executed cases** | No failed attempts or subsets counted again | **46** | **413** |

The first AI command also named Inv39_CrisisFailOpenTest, but that file contributed
no JUnit cases: its nested Pest description did not match that filter. Only its
actual receipt17/contour4 cases are counted. The first focused FSM command then
selected no tests (`lb21f3f72cb`, module exit 3, host wrapper exit 0). It is
NOT RUN, not GREEN. The corrected exact scenario filter executed F1. F1 has no
owner-boundary manifest entry, so method-text selection requires no companion
owner fixture. Existing boundary-class method filters include the class `$`
discovery branch required by CHECKS.md.

## Evidence boundaries

M1–M4 use named AI/Commerce facts and the actual Moderation adapter, resolver and
local event bus. They prove consumer mechanics, not a production provider or
authority. B1/B2 use `moderation_runtime`; B2 retains one failure alert and avoids
repeating the fork when the frozen wire has no student context.

A1 uses actual `ai_runtime` persistence for `chatom_message`, `msg_held_message`
and `sockit_post`, one bound local signal and a null delivery timestamp. The
remaining receipt cases preserve source/crisis/student/school correlation,
unsupported/malformed receipt refusal, first-receipt deduplication and sender
forgery denial. Their remote publication is a transport fixture.

Notifications component cases use real local custody and runtime LOGIN, with a
transport publication fixture and named Identity contract facts. Actual delivery
claims come from C1–C3: separate Identity, School and Notifications applications,
current authoritative parents/contacts, real HTTP and relay, committed native
parent inboxes and a bound E1 receipt consumed once by AI. One shared PostgreSQL
holds owner schemas/LOGINs with independent connections and transactions.

The owner-approved meaning is **native parent inbox persistence plus E1 receipt**.
It is not human reading, external-channel acceptance, sandbox acceptance or local
outbox enqueue. The independent contour starts with an AI-reported crisis and
does not prove Moderation prescreen origin. The separate Moderation school-admin
inbox is not substituted for the AI parent receipt.

## Exact OPEN criteria and resumption

- **P1 / Q08:** the frozen `moderation.prescreen.request` payload has no student
  context, accepts only `body` in its snapshot, and forbids extra fields. The
  owner must adopt an authoritative student-context/binding contract. No student
  is inferred from free text, object_id, an actor label or the caller payload.
- **P2:** owner-to-AI user/deferred principal and production crisis handoff
  authority remain owner-deferred. Resumption requires an approved owner-audience
  mechanism and its actual owning adapters; no credentials or delegation are
  fabricated here.
- **P3:** after P1/P2, execute the original allow/hold/reject prescreen chain with
  factual source provenance, exactly one persisted AI crisis, current mandatory
  parent inbox custody and the matching once-only receipt. Preserve the no-risk
  zero-event criterion on that same adopted boundary.

Manual V2 remains FAIL for the original cross-owner acceptance. This records the
available independent proof and exact unsupported criteria without closing the
parent. No new wire fields, event version, grants, schema, subscriber/enrollment,
backfill/HWM or provider product is introduced. R03 F2/Q14 remains RED with its
review/correction limits exhausted.

No shared test helper, owner grouping, dependency or production implementation
changed, so there is no new full-owner trigger. Existing broad AI472 evidence
remains historical; it is not extended to changed inputs. No broad/full/ALL15
gate or schema acceptance is claimed. Privacy/homework/retention/binding and
interactive batches were not replayed. `commerce.credit_gate.reserve` and
`commerce.credit_gate.release` are removed from the live operation catalog and
recorded in `contracts/_cutover/adr-007.json`.
