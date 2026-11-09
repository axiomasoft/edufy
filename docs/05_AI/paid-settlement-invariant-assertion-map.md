# Paid settlement invariant assertion map

Current domain criteria, source pins and unresolved obligations are recorded below. Component evidence retains its original limits. Execution labels and dated receipts in the historical correspondence describe provenance; they are not inputs to current validation or evidence of whole-program acceptance.

Bounded U7b child; original C4.2 remains OPEN. Five historical files are replaced by executed owner-native assertions. CreditGateTest stays pending:C4.2: its denial metric, expiry notification delivery and overdue financial admission predicates remain OPEN. No original is deleted.

The removed shared AI/Commerce completion transaction is replaced by two durable local commits. Commerce capture changes reservation state, account balance, ledger and command outcome atomically. AI persists the payment choice before IO, fences unknown outcomes, and publishes/attests only after capture confirmation. After a remote commit and local crash it resumes finalization or asks status using the same operation; it never rolls back remote money by pretending both owners share SQL. Lease expiry retains custody.

These are component migrations with current owner facts and test credentials. They provide no real LLM/provider, financial-holder principal, nested Journal-to-AI production authorization, or whole-C acceptance. F02 and R02 receipts describe their recorded closures only; this document does not extend that historical acceptance. R03/F2 and StartSession are untouched.

## Original sources

- `modules/ai/AiCore/tests/Feature/Invariants/Inv41_42_ConsumeAndAtomicityTest.php` — SHA-256 `3c7102943c00b30a8c0ab5865c4bb4980847e66af14899e72b516857d8e63fe6`. Retained unchanged.
- `modules/commerce/Billing/tests/Feature/Gate/CreditGateTest.php` — SHA-256 `1df9a3f43ee05ae51b816cd9e0e81431421992d5890cd1de117b97eb962e832c`. Retained unchanged.
- `modules/commerce/Billing/tests/Feature/Invariants/Inv06_46_SingleConsumePerRunTest.php` — SHA-256 `6cc5816f41b69819ad3145a11c20be8c0f357598745e76d4289b32d79f98b3d2`. Retained unchanged.
- `modules/commerce/Billing/tests/Feature/Invariants/Inv41_ConsumeInCompletionTransactionTest.php` — SHA-256 `2f268891966952366dc9e7b88ce249dd9885430345f9969ae709f467e5a76887`. Retained unchanged.
- `modules/commerce/Billing/tests/Feature/Invariants/Inv48_BalanceGateTest.php` — SHA-256 `946e59b6741de1e2eb84b48c896bd2942be0e779477764bfa3bef67410faf37c`. Retained unchanged.
- `modules/commerce/Billing/tests/Feature/Ledger/LedgerConsumeAtomicityTest.php` — SHA-256 `86193908ead57c98de9c1eae2537cafbedd4bcd3304aba34a33d2b988854a327`. Retained unchanged.

## Every original test assertion block

All expectations inside each named block are accounted for, including the explicitly open metric/delivery/policy predicates. Native replacements intentionally change the removed cross-owner storage/transaction expectation; they do not claim the old synchronous implementation ran.

| ID / original line and exact assertion block | Successors | Disposition and semantic replacement |
|---|---|---|
| O1 / L30 `частично: денежное плечо — P9 detector returns zero until priced failures exist` | A19, A25, A34, P6 | **native**. Clean payment custody now means no consume before capture, release without a debit, and uncertain provider work retained without release or replay. No foreign ledger scan. |
| O2 / L34 `частично: денежное плечо — P9 flags priced terminal failures for later consume checks` | A19, A39, A34, P6 | **native**. The former partial priced-failure hint is replaced by persisted uncertain execution and reserved custody, with no settlement/provider replay; a known cancelled pre-dispatch run releases without consume. Legacy task failure no longer fabricates a settled economic outcome. |
| O3 / L53 `inv 42 detector returns zero on a clean database slice` | J1, A24 | **native**. A populated owner mark with an attested AI fact is clean. Native AI is unattested both while queued and after capture awaiting confirmation; only the initiator confirmation makes it attested. Empty domain scans are not the sole positive. |
| O4 / L58 `inv 42 detector returns domain rows attested before confirmation` | J2, J1, A24 | **native**. Journal owns the injected AI-origin mark and returned submission/task pairs; false owner attestation flags the mark and prevents normal writes. AI owns the awaiting-confirmation versus completed predicate. Component facts do not certify the deferred production Journal-to-AI principal protocol. |
| O5 / L46 `reproduces canon A.7: 75 balance and price 1.0 allow 75 of 120 reserves` | P1 | **partial**. Preserves exactly 75 holds and 45 insufficient-credit denials from 120 attempts at balance 75/price 1. The old GateMetrics dailyDenials >=45 assertion remains OPEN: durable ReserveCredits does not emit that metric. |
| O6 / L83 `serializes concurrent reserves so balance 10 and estimate 8 allow only one slot` | C2 | **native**. The original five sequential attempts become five actual commerce_runtime processes at balance 10/estimate 8: one hold, four refusals, amount 8. |
| O7 / L114 `excludes awaiting_confirmation tasks older than 24 hours while preserving task and slot` | P2, A6, A34 | **native**. The adopted durable contract changes automatic TTL exclusion: expiry blocks dispatch but never frees a busy hold. Preserve the reservation/task history and funds until explicit release or known capture; no foreign AI status/slot SQL. |
| O8 / L161 `escalates expired reservations only once through billing:reservations:escalate` | OPEN | **open**. OPEN: the old billing:reservations:escalate -> Notifications once-only delivery assertion has no adopted durable reservation notification/receipt counterpart. No outbox enqueue is claimed as delivery, and no notification protocol is invented. |
| O9 / L253 `reserves old queued and running tasks but excludes only expired confirmation and terminal tasks` | P3, C5 | **native**. Commerce aggregates its reserved/expired holds, excluding settled release, rather than estimating from queued/running/confirmation/completed AI rows. Retain both live and expired funds. The foreign ai_tasks_gate_idx/INCLUDE assertion is replaced by an executed owning bil_reservations aggregate and its actual EXPLAIN carrier. |
| O10 / L270 `aggregate explain plan uses the canonical ai_tasks carrier` | P3 | **native**. EXPLAIN is executed against the actual bil_reservations aggregate, replacing the removed cross-owner ai_tasks carrier. |
| O11 / L285 `binds a priced CreditGate implementation from Billing` | A15, A17, B5 | **native**. Priced admission now uses the configured durable RunIntentGate and real intent/task dispatch; no legacy in-process CreditGate fallback. Its old binding is historical compatibility, not proof of paid admission. |
| O12 / L289 `denies reserve when no paying account exists for the subject` | P4, A16 | **native**. Unknown paying account creates no Commerce reservation/consume. A refused or unknown owner answer creates no AI task and remains durable for reconcile. |
| O13 / L301 `blocks new runs when overdue policy is block_new_ai` | OPEN | **open**. OPEN: block_new_ai overdue-invoice admission exists only in the legacy Gate path. Native Reservations ReserveCredits neither queries invoices nor invokes that gate. Choosing or adding native financial admission policy/authority is outside this assertion-migration child. |
| O14 / L338 `rejects paid ai_tasks rows without credit_account_id at the database layer` | B2, B3, B4 | **native**. The CHECK is proved at AI, its real owner: paid tasks require an account OR opaque durable reservation. Retain negative SQL CHECK, injected invalid detector row, valid reservation and cross-school isolation; no AI schema dependency in Commerce. |
| O15 / L34 `detector returns zero on a clean database slice` | P5, P9, A22, A23 | **native**. Clean accounting uses an owning reservation-backed canonical consume plus no reference-less entries. AI blocks output/attestation while capture is unknown; no Commerce SQL over AI completed tasks. |
| O16 / L39 `detector returns completed priced tasks missing a canonical consume after the grace window` | A22, A23, P5 | **native**. Replace the delayed cross-owner completed-task scan with the persisted capture/publication gate: task completion/output cannot authorize unpaid work, and repeated finalization never sends another capture. |
| O17 / L61 `detector returns consume rows without a reference` | P9 | **native**. Retains the deliberate imported-history violation: the actual local detector returns exactly the injected unreferenced consume. One explicitly named test-only capability is enabled temporarily; production default denial is asserted and restored. |
| O18 / L85 `rejects a second consume for the same reference through the partial unique index` | P7 | **native**. Retains the real partial unique-index refusal for a second consume of the canonical bil_reservation reference, plus unchanged balance and one ledger row. |
| O19 / L108 `rejects consume writes without a reference through AppendEntry` | P8 | **native**. Retains the exact AppendEntry non-empty reference error, zero consumes and unchanged account balance. |
| O20 / L35 `detector returns zero on a clean database slice` | P5, P6, A23, A34 | **native**. Clean native custody replaces remote orphan/terminal scans: captures reference a real reservation/account; release has no consume; unknown provider outcome remains funded/private. |
| O21 / L40 `detector returns orphan consume rows and terminal failures that still carry consume` | P6, P11, A31, A39 | **native**. Missing reservation and foreign caller cannot capture. A failed consume rolls back captured custody; orphan reserve is compensated without LLM; rolled-back provider response stays uncertain. No lookup of a foreign failed/missing task or invented shared transaction. |
| O22 / L88 `rolls back a consume when the surrounding transaction fails after append` | P10, P11, W3, A45 | **native**. Preserves rollback after append in the owning Commerce transaction, including state/account/ledger and receipt. AI output/metering/task/inbox commit locally; a confirmed remote capture survives AI local rollback and is reconciled, not globally rolled back. |
| O23 / L26 `detector contract: aggregate explain plan uses the canonical ai_tasks carrier` | P3, C2 | **native**. Preserves the executed aggregate carrier and exact balance10/estimate8 admission bound, now in native Commerce custody. |
| O24 / L41 `serializes parallel reserves so balance 10 and estimate 8 allow only one slot` | C2, C4 | **native**. Five physical runtime workers prove one funded hold; concurrent capture/release proves a single winning transition and at most one debit. |
| O25 / L32 `rolls back a consume when the surrounding transaction fails after append` | P10, P11, W3 | **native**. Preserves the original post-append rollback exception and single prior grant; strengthens to reservation state/captured amount/account balance rollback and failed receipt commit. |
| O26 / L57 `links a completed priced task from the canonical ledger only` | P5, A22, A28, A30, A45, W4, W5 | **native**. The canonical ledger now attributes consume to bil_reservation and its paying account. AI retains task->intent->reservation binding and publishes only after confirmed capture. Commerce commit precedes AI finalization; loss/restart recovers by saved command/status without another debit/provider call. No cross-owner synchronous transaction. |

## Executed successors

Each reference names the actual Pest declaration at the owning source, with a frozen source hash in the machine-readable evidence mapping. Every referenced file ran with zero failures/errors/skips; counts below come from the canonical runner per-file result, not declarations.

- **A6**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:239` — `retains legacy task state and slot on every automatic terminal money edge`.
- **A15**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:386` — `admits a paid run with a reserved intent, links it to the task, and skips free runs`.
- **A16**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:406` — `creates no task when commerce refuses or does not answer, keeping the intent for reconcile`.
- **A17**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:422` — `commits a queued paid task and dispatch without provider IO`.
- **A19**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:465` — `persists uncertain provider outcomes and refuses blind retries`.
- **A22**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:514` — `captures outside SQL locks before publishing a paid result and replays only local finalization`.
- **A23**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:539` — `keeps a lost capture reply durable and blocks exposure, cancellation and opposite settlement`.
- **A24**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:559` — `keeps a captured paid homework proposal unattested until its initiator confirms without another capture`.
- **A25**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:585` — `persists release before IO and never dispatches the provider after release was selected`.
- **A28**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:638` — `recovers a crash after confirmed capture without repeating Commerce IO or the LLM`.
- **A30**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:689` — `reconciles a lost settlement reply by status or retries exactly the saved command outside SQL locks`.
- **A31**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:719` — `compensates an orphan reservation and fences a late task link without a provider call`.
- **A34**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:793` — `does not release an uncertain provider outcome or start a provider on an expired lease`.
- **A39**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:960` — `retains uncertain custody when the known-response transaction rolls back before commit`.
- **A45**: `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php:1095` — `rolls back output metering task completion and inbox finalization together on publication loss`.
- **B2**: `modules/ai/AiCore/tests/Feature/Invariants/Inv46_48_CreditGateContractTest.php:32` — `detects an injected missing payment reference while accepting an opaque durable reservation`.
- **B3**: `modules/ai/AiCore/tests/Feature/Invariants/Inv46_48_CreditGateContractTest.php:48` — `rejects a paid native task with neither account nor reservation through the real CHECK`.
- **B4**: `modules/ai/AiCore/tests/Feature/Invariants/Inv46_48_CreditGateContractTest.php:55` — `keeps a valid reservation-backed task outside another schools detector slice`.
- **B5**: `modules/ai/AiCore/tests/Feature/Invariants/Inv46_48_CreditGateContractTest.php:64` — `requires configured durable Commerce admission without a legacy or unpriced fallback`.
- **C2**: `modules/commerce/Billing/tests/Feature/Reservations/ReserveConcurrencyTest.php:89` — `preserves the original balance ten estimate eight single winner under five real reserves`.
- **C4**: `modules/commerce/Billing/tests/Feature/Reservations/ReserveConcurrencyTest.php:112` — `lets exactly one of parallel captures and releases win and debits the ledger at most once`.
- **C5**: `modules/commerce/Billing/tests/Feature/Reservations/ReserveConcurrencyTest.php:129` — `preserves an expired busy hold under competing runtime debits and a second reserve`.
- **J1**: `modules/school/Journal/tests/Feature/Invariants/AiAttestationInvariantTest.php:25` — `keeps a populated attested mark clean and refuses an unconfirmed owner fact before writing`.
- **J2**: `modules/school/Journal/tests/Feature/Invariants/AiAttestationInvariantTest.php:44` — `finds imported unconfirmed marks and retains exact returned submission task pairs only in the current school`.
- **P1**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:43` — `preserves canon A.7 with 75 funded reservations and 45 denials without AI slots`.
- **P2**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:61` — `keeps expired custody funded until explicit settlement and leaves its history intact`.
- **P3**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:75` — `aggregates only unsettled owning reservations including expired holds`.
- **P4**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:92` — `denies an unknown account without creating a reservation or consuming money`.
- **P5**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:99` — `links exactly one canonical consume to the captured reservation and its paying account`.
- **P6**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:115` — `releases without a consume and refuses a late capture or a foreign caller`.
- **P7**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:129` — `rejects a duplicate consume reference through the physical unique index`.
- **P8**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:140` — `rejects reference-less consumes before appending or changing the balance`.
- **P9**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:149` — `detects an injected unreferenced consume while ignoring a valid canonical capture`.
- **P10**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:180` — `rolls back capture state ledger and balance together when the owning transaction fails`.
- **P11**: `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php:196` — `restores reserved custody when a ledger failure follows the terminal reservation write`.
- **W3**: `modules/commerce/Billing/tests/Feature/Reservations/WireDurabilityTest.php:106` — `rolls back capture and ledger when the command outcome cannot commit`.
- **W4**: `modules/commerce/Billing/tests/Feature/Reservations/WireDurabilityTest.php:124` — `recovers a lost commit acknowledgment from the durable outcome without another debit`.
- **W5**: `modules/commerce/Billing/tests/Feature/Reservations/WireDurabilityTest.php:143` — `recovers after a worker is killed between SQL commit and its response`.

## Proof and accounting

- Commerce: `php tools/bin/test commerce 'PaidSettlementInvariantTest|ReserveConcurrencyTest|WireDurabilityTest'`; final run recorded in `storage/hybrid/c42-paid-settlement-invariant-migration/commands.json`. Three files: 11 + 5 + 7 = 23 cases, including one newly added exact-bound concurrency case.
- Journal: `php tools/bin/test school 'AiAttestationInvariantTest|JournalDetectorsTest|SubmissionBoundaryTest'`; `l1e801a1853`, 35 cases (new owner migration 2; existing 5 + 28). The actual local scan was repaired from raw queries to its own tenant-scoped Eloquent models, preserving all four predicates and default SQL guards.
- AI: `php tools/bin/test ai 'RunIntentTest|RunIntentRollbackTest|AiTaskFsmTest|Inv46_48_CreditGateContractTest'`; `l9c9a8f8c35`, 102 cases = 76 + 6 + 20. Pest removes underscores from its generated class name, so the final alternative in this filter did not execute the paying-context file. That file ran separately with `php tools/bin/test ai CreditGateContractTest`, `l4405388f56`, 5 cases. No phantom five cases are credited to the first run.
- Final nonoverlapping proof total: Commerce 23 + Journal 35 + AI 102 + paying context 5 = 165 cases. New cases: Commerce11 + concurrency1 + Journal2 + AI1 = 15, already included in 165. Failed attempts and earlier successful subsets are retained but never added to this total. Empty companion-module reports are NOT RUN, not passed.
- Mapping inventory: 26 original blocks. 23 have native semantic proof; one capacity block is partial because its old metric is open; two blocks (notification and overdue policy) are open. Five of six source files can be replaced; CreditGateTest stays pending. Parent pending inventory changes 19 -> 14 only after canonical proof and ledger update.
- Detailed commands, exits, native input digests, source/vendor/target closure and artifact hashes are retained under `storage/hybrid/c42-paid-settlement-invariant-migration/`. No schema, fixture grouping, shared test helper or dependency changed; no full-owner suite, broad gate or clean-install claim.

## Static acceptance limitation

Workspace, generated manifest, ledger, contracts/compatibility, Deptrac and all 33 static architecture rules pass. All eight affected composer dependency analysers exit 0. The additional level-4 PHPStan isolation gates for AI, Commerce and School each exit 1: 63, 20 and 1 diagnostics respectively. The diagnostic files are unchanged from the starting HEAD; the changed Journal adapter has none. School reports Contingent K2Binding.php:93 (always-true Throwable instanceof); AI/Commerce report existing model-property/PHPDoc and narrowing diagnostics. No thresholds or ignores were changed. Full child V2 is therefore FAIL/blocked, in addition to the three retained CreditGate expectations. Exact raw diagnostics, commands and unchanged-source proof are in the ignored evidence directory.

## Resumption conditions

CreditGateTest cannot be marked replaced until native overdue admission and denial metric behavior have adopted owner semantics and the expiry-notification assertion has an accepted durable owner notification/receipt path. No such protocol or policy is invented here. Financial holder/service-caller authorization remains F03/Q10; real provider and nested principal acceptance remain unavailable. This child cannot close original C4.2. The coordinator retains those obligations in C, rather than forwarding them to D.
