# Knowledge-map material binding assertion map

Current domain criteria, source pins and unresolved obligations are recorded below. Component evidence retains its original limits. Execution labels and dated receipts in the historical correspondence describe provenance; they are not inputs to current validation or evidence of whole-program acceptance.

This bounded child proves AI-local handling of named catalog-topic and current consent facts on committed AI records. The four historical methods remain unchanged and **pending:C4.2**. Actual Content lookup/delivery and the original foreign deletion predicate remain OPEN. C4.2, C and D remain OPEN.

## Original correspondence

`modules/ai/AiCore/tests/Feature/KnowledgeMapMaterialBindingTest.php` has SHA-256 `6b010f6e5d4370f14970e55c33d54f7cc273eff71d4617d0bb589a883b8a6e1b`. The [predicate map](knowledge-map-material-binding-assertions.json) preserves all four full method blocks, their hashes, four assertion chains and six exact predicate expressions/hashes. It identifies the executed successor expression, location and hash for each supported consumer predicate. Byte-for-byte source, method excerpts and required source/input copies are retained in `storage/hybrid/c42-native-knowledge-map-material-binding/`.

| Original method | Successor | Proven consumer behavior | Remaining original criterion |
|---|---|---|---|
| O1 resolves catalog topics by key through TopicResolutionPort | N2 | The named answer is non-null and retains exactly its ID and `homework-fractions` key. | P1: actual Content-owned lookup delivered to AI. Content's own adapter implements its local port, not the AI contract. |
| O2 binds kb_topic_id when applyRunResult carries a catalog topic key | N3 | Actual AI platform and school rows retain the named topic ID; an update preserves row identity, origin and binding while incrementing sessions. | P1: actual Content fact delivery remains separate from this consumer proof. |
| O3 leaves kb_topic_id null when the catalog topic key is unknown | N4 | An answered unknown creates a real AI row with a null reference in both returned data and persisted state. | P1: actual Content-owned unknown lookup and delivery. An unavailable answer is never treated as unknown. |
| O4 nulls kb_topic_id when the catalog topic row is deleted | OPEN | No successor is claimed. The exact original `expect(KnowledgeMapEntry::query()->whereKey($entry->id)->value('kb_topic_id'))->toBeNull();` is preserved. | P2: the owner boundary has no adopted deletion/authority protocol implementing this behavior. |

These are five mapped consumer predicates plus one OPEN deletion predicate, not six runtime cases. No historical file is replaced or promoted. The effective pending:C4.2 inventory remains **12→12 paths**: 11 test files and one support file. Seven of those historical test files belong to AI and remain deferred in the canonical run.

## Native boundary and denial proof

`NativeKnowledgeMapMaterialBindingTest` uses the existing `InteractiveWorld` facts behind named `ConsentService` and `TopicResolutionPort` collaborators. The only Platform fixture answer is an explicitly answered empty erasure-request list. It supplies no parent-link authority, consent policy, Content selection algorithm, deletion event or erasure authority. The existing canonical Identity fixture creates four reference accounts in its own owner process. Content and School references are opaque UUIDs; neither owner's executable fixture or ORM enters AI.

All nine native cases assert an actual `ai_runtime` LOGIN and use committed AI rows. N1 invokes the actual production-bound unavailable topic adapter by key and ID, then attempts binding and proves no write. N5 checks fresh school and platform denial, denies a previously prepared binding after consent changes, preserves the existing row byte-for-byte, blocks a new row and permits a subsequent current grant. N6 proves topic and consent unavailability preserve an existing binding and prevent a new row. N7 refuses when the required Platform erasure fact is unavailable. N8 rejects a caller transaction before any foreign topic/consent read; N9 refuses a prepared binding in another tenant context. The named topic, consent and erasure reads also assert zero local transaction depth. School and platform consent scopes and restoration of the caller's school are checked explicitly.

The existing production implementation already satisfies these local predicates; no production source, catalog, grant, schema, authorization rule or shared helper changed. No temporary capability admission is needed. The topic column is nullable and has no foreign FK. Content's `TopicResolutionAdapter` implements `ContentStudio\Application\Ports\Ai\TopicResolutionPort`; AI independently binds `ContentTopicResolutionUnavailable` pending C4.3. That producer adapter is not evidence of delivery to AI.

## Execution and frozen inputs

- `php tools/bin/test ai NativeKnowledgeMapMaterialBindingTest`: exit 0, run `l7baec6ece6`, **9 passed / 164 assertions**, no failures/errors/skips.
- The new real-LOGIN class grouping requires the full affected AI owner suite: `php tools/bin/test ai`, exit 0, run `l3669d4276a`, **464 passed / 3,387 assertions**, no failures/errors/skips. The target nine cases are included, never added again. Seven historical AI files remain deferred.
- Formatting finished before the target and full suite. Both runs used identical frozen PHP, fixtures, dependencies, grouping and production catalogs. The subsequent ledger edits record actual proof and keep the original pending; they do not change executable test selection. The final receipt verifies that bridge, all source/expression hashes and actual source/vendor correspondence.
- Exact commands, exits, times, run/result paths, candidate HEAD, relevant input freezes and log hashes are in `storage/hybrid/c42-native-knowledge-map-material-binding/commands.json`. The same directory retains `final-receipt.json`, `vendor-correspondence.json`, `evidence-verification.json` and the original source copies. Applicable Pint, workspace/manifest, ledger, contracts, Deptrac, static architecture and default-level AI isolation/CDA checks are recorded there.
- No behavior test failed. The initial read-only Docker network probe used the wrong name; the existing `edufy-pint_tools` network was then inspected and reused. `initial-probes.json` retains that unsuccessful command. Both Compose UID/GID variables are supplied; no formatting network or broad prune was introduced.

No broad/full/ALL15 gate, per-child review, plan mutation, commit or successor execution is claimed. There is no schema change requiring an additional clean-install gate. R03F2/Q14 remains RED with review 2/2 and correction 1/1 exhausted; it was not changed or reviewed here. The retention document's stale “closed-withdrawal foreign boundary” phrase is corrected against the existing homework evidence: enabled capability, actual PostgreSQL 42P01 and an unbound interface.

## Open criteria and resumption

P1 requires actual Content-owned known/unknown resolution delivered through the adopted AI consumer boundary with current authorization. Named facts cannot close it. P2 preserves the exact post-Content-delete NULL predicate; resumption requires an adopted owning deletion/authority protocol that implements that behavior. No foreign FK, direct Content mutation of AI, synthetic cascade or invented deletion event is added. These are explicit remaining original criteria, not failures of the completed bounded consumer proof.

The closest independent candidate is a separate audit/migration of the native AI session/context/media/Socratic predicates in `Acceptance/InteractiveEndToEndTest.php`, preserving its actual Content material, provider and paid-delivery criteria as OPEN where unsupported. The coordinator must select and bound that batch; it is not started here. Completed paid, privacy, homework and retention batches are not repeated.
