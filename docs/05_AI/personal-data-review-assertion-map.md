# Personal-data review assertion map

Current domain criteria, source pins and unresolved obligations are recorded below. Component evidence retains its original limits. Execution labels and dated receipts in the historical correspondence describe provenance; they are not inputs to current validation or evidence of whole-program acceptance.

This bounded batch proves the existing AI-local review, exclusion, tombstone, erasure and serialization mechanics without loading another owner's executable fixtures. It also moves the original zero-retention assertion to the existing Platform settings owner. Both historical files remain frozen and **pending:C4.2** because their real-owner execution criteria are incomplete. This child does not close C4.2, change consent/retention policy, or forward an obligation to D.

## Frozen originals and assertion correspondence

- `modules/ai/AiCore/tests/Feature/PersonalData/AiPersonalDataLifecycleTest.php`: SHA-256 `c936b84e1deaf69cee9ce97b29c5ab285c28d2a95fc0053db0c35782de367a14`.
- `modules/ai/AiCore/tests/Feature/PersonalData/ConsentExclusionReviewTest.php`: SHA-256 `a6078dd43f385183e7b60e4868b9bd66a246812c779414175b6351ed1e4ed76f`.

[The assertion mapping](personal-data-review-assertions.json) preserves all 60 original assertion expressions and their SHA-256 hashes, the nine original test method hashes, the rejection helper hash, and exact successor declarations, source hashes and canonical executed result references. The full original method excerpts and byte-for-byte source copies are also retained in `storage/hybrid/c42-native-personal-data-review-migration/originals/` and `original-assertions.json`. Loops remain loops: 60 source expressions are not 60 runtime testcases.

| Original method | Successor | Proven behavior and remaining boundary |
|---|---|---|
| O1 / L64 lifecycle coverage | D1 | Actual owning local declarations for all eight current models, concrete policies and erasure handlers. Real Platform registry traversal/scheduling remains open. |
| O2 / L81 reviewed tombstones and crisis retention | N5 | Actual knowledge, recommendation and summary rows are human-tombstoned; skeleton IDs/task remain; payload is anonymized; crisis row and legal-basis report remain. Platform request/authority/traversal/hold answers are explicit component facts. |
| O3 / L149 revoke blocks new profile rows | N2 | Current deny fact blocks a new AI write and preserves the old row. Actual Identity parent grant/revoke authority remains open. |
| O4 / L198 aggregate without topic export | N3 | Original 2 topics, 2 disciplines, 5 sessions, average 0.7; strengthened to two real source-school origins and 1 total error. No topic API or exported topic rows. |
| O5 / L233 reject zero retention days | P1 | Actual Platform canonical definitions have min=1; actual owning writer refuses zero for both keys and retains defaults90/180. No duplicated settings implementation in AI. |
| O6 / L48 scopes, regrant, per-target exclusion | N4 | Distinct school rows; school revoke blocks A while B writes; 72-hour SLA/queue; idempotent exclusion; aggregate3→2 with old row retained; regrant accepts future write; distinct new episode exposes both eligible targets; platform revoke blocks knowledge/recommendation/summary; other-school reviewer denied. History/current decisions are named owner facts, including one ID per answered episode. Repeated Identity revoke deduplication and real reviewer/principal authority remain open. |
| O7 / L97 human review before erasure | N5 | Erasure refuses before a matching human tombstone resolution; overdue disappears after resolution; numeric knowledge content zeroed; aggregate excludes it; crisis archive remains. Actual SubmitErasureRequest/scheduler and Platform moderator authority remain open. |
| O8 / L125 lawful hold and append-only resolutions | N6 | Content/mastery retained under named hold, excluded from aggregate, no tombstone; pending clears; actual UPDATE and DELETE triggers refuse with append-only error; retained count1. Actual lawful-hold authority remains open. |
| O9 / L161 two-connection episode isolation | N8 | Two independent processes authenticate as ai_runtime on committed rows, use explicit platform tenant context, observe a real PostgreSQL Lock wait, converge on one old-episode resolution, and leave exactly the distinct next episode pending. Actual Identity revoke runs in another owner; this is not a proof of a shared revoke/resolution transaction. That original cross-owner requirement remains open. |
| H1 rejection helper | N2/N4 | ValidationException must carry the consent error; missing denial still fails the test. |

## Component boundary and execution

The new fixture supplies separately named ConsentHistory, PrivacyReviewAuthority, ErasureReviewSource, RetentionHoldFacts and traversal answers. It delegates current consent facts to the accepted InteractiveWorld fixture. It does not implement owner authorization, parent linkage, consent policy, erasure scheduling or hold discovery. Platform erasure request answers are keyed by contour and subject, so a platform request is not falsely repeated as a school request.

Six existing disabled local review/erasure capabilities are admitted only in a disposable test catalog. The application base path is restored on teardown; production manifests are unchanged. N1 asserts each production capability is still disabled and actually refuses. N7 additionally proves that withdrawing a named current authority answer denies pending, queue and resolution without changing a row. These component positives do not establish production Platform moderator authority.

Native successor refs (N1–N8 executed in `storage/hybrid/local/l7a79be4dca/AiCore.json`; D1 in `storage/hybrid/local/l41bbe9e82e/AiCore.json`; P1 in `storage/hybrid/local/l610ed81744/Platform.json`):

- **N1**: `modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php:91` — `test_production_review_and_erasure_capabilities_remain_unavailable`.
- **N2**: `modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php:105` — `test_revocation_blocks_new_profile_rows_but_preserves_existing_rows`.
- **N3**: `modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php:117` — `test_cross_school_aggregate_exposes_only_original_person_totals`.
- **N4**: `modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php:144` — `test_scoped_episodes_regrant_and_per_target_exclusion_preserve_history`.
- **N5**: `modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php:189` — `test_human_tombstones_all_personal_artifacts_and_erasure_retains_crisis_and_skeletons`.
- **N6**: `modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php:244` — `test_lawful_hold_excludes_content_and_sql_resolutions_are_append_only`.
- **N7**: `modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php:275` — `test_current_authority_denies_pending_queue_and_resolution_without_mutating_rows`.
- **N8**: `modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php:296` — `test_two_runtime_processes_serialize_resolution_and_leave_the_next_episode_pending`.
- **D1**: `modules/ai/AiCore/tests/Feature/Invariants/LifecycleRegistryCoverageTest.php:21` — `declares retention and erasure for every existing AiCore personal-data model`.
- **P1**: `modules/platform/Platform/tests/Feature/AiPrivacyRetentionSettingsTest.php:14` — `rejects zero AI task and prescreen retention days through the canonical Platform catalog and writer`.

## Evidence and accounting

- Target run: `php tools/bin/test ai NativePersonalDataReviewTest`, `l7a79be4dca`: 8passed/95assertions, zero failures/errors/skips.
- The new real-LOGIN class grouping triggers the complete affected AI owner suite: `php tools/bin/test ai`, `l41bbe9e82e`: 449passed/3109assertions, zero failures/errors/skips; 9 deferred historical files remain deferred. This includes N1–N8, D1 and the existing consent/authority/profile clients. No other owner's fixture/grouping changed; Identity is provisioned only as the existing canonical-reference owner fixture.
- Original settings predicate: `php tools/bin/test platform AiPrivacyRetentionSettingsTest`, `l610ed81744`: 1passed/6assertions, zero failures/errors/skips.
- After that full suite, one assertion was strengthened to require the exact pending episode ID. The final target run re-proves all8cases/95assertions. `ai-owner-closure-bridge.json` proves the exact single-expression replacement and identical remaining AI closure; production code, fixtures and grouping are unchanged. The final aggregate uses441 unaffected full-suite cases +8 final target cases +1 Platform case.
- Nonoverlapping final proof is **450cases/3115assertions** (AI441+8 + Platform1). D1 is inside441; the earlier target8 are replaced, never added again. New cases are9 (AI8 + Platform1), already included in450.
- Parent pending inventory is **14→14 ledger paths** (13 tests and1 support). No historical file is replaced or promoted. Seven original test blocks retain owner/component limits; two blocks (aggregate and settings) have native proof. The existing native declaration proof is reused through its newly executed full-owner run, without claiming Platform behavior.
- Exact commands, exits, logs, failed attempts, input/source freezes, canonical results and whole path-package source/vendor correspondence are retained under `storage/hybrid/c42-native-personal-data-review-migration/`. Default-level isolation and isolation-gate pass for AI and Platform, including their dependency analysers. Workspace, generated manifests, ledger, contracts/compatibility, Deptrac, architecture rules and Pint pass. The earlier extra level4 RED is retained predecessor diagnostics and is not repeated as a new mandatory gate. No commit, plan mutation, schema change, clean-install claim, broad/full gate or review is performed. R03F2/Q14 is untouched.

The first target attempt could not allocate a Docker network because the default address pools were exhausted. Only the unused formatting network created by this run was removed; no unrelated resource was changed. Later failures were local fixture mistakes (duplicate seeded agent, incorrect expected SQLSTATE, and an erasure fact initially returned in both contours); their logs are retained and their owning fixes passed the final checks.

## Open criteria and resumption

Actual Platform request submission, school traversal/scheduler delivery, lawful-hold authority and current Platform moderator authority remain unavailable at the AI production ports. Identity's current School permission API exists, but positive Platform authority depends on its unavailable PlatformModerationReader. A named local granting fact cannot satisfy it. Real user/deferred-principal propagation and repeated Identity revoke semantics also remain unproved here. Resume those exact criteria only with the adopted owner implementations/protocol and authorized principal; do not trust actor IDs from payloads or infer a cross-owner transaction.

The closest independent remaining assertion batch is `Inv44_SubjectWithdrawalTest.php`, subject to its own original-source/owning-handler audit; it was not started. Coordinator alone chooses it or any successor and records plan state.
