# A2 Files — independent implementation review

2026-10-08. Reviewer did not author implementation. `pwd` and `git rev-parse --show-toplevel` both returned `/home/vostrikov/projects/edufy`; worktree contained Files, Identity and common author changes. Review wrote only this tracked-path report and disposable ignored output under `storage/hybrid/a2-files-independent-review/`. No implementation edit, commit/push, .env, DB or network execution. No Insiders/SwissKnifeMan project/tool access.

Read ACTIVE/status, A2 Freeze 1, Files detail/report, cheap-batch detail review, revised source-gate detail, actual Files/tenant/common typed diff and Files receipts. This is bounded owner implementation review and source-gate **design** recheck, not source-harness implementation acceptance, final artifact acceptance or A2 completion.

## Findings first

1. **Major, common typed composition — symbolic event lacks actual AST witness.** `scripts/hybrid/composition.py:300` accepts `event_semantics=symbolic`, checks only a nonempty event and drops it from executable class validation. Independent in-memory mutation of the actual Files handler to `event=Identity\\InventedForeignEvent` with symbolic semantics compiled successfully (`ACCEPTED structure 333`). There is no source registration literal for that invented event. Require a source-backed AST witness for the exact listener registration before symbolic semantics bypass class validation. Hashing the surrounding PHP file or receiving an explicit semantics flag is insufficient. This is common-author work, not a Files handler defect: its real event is `Illuminate\\Database\\Events\\ConnectionEstablished` and real execution was verified.

2. **Major, common typed composition — executable listener/ability callable is not validated.** `declares()` admits interfaces/traits/enums as well as classes and `validate_fragment()` validates FQN existence, not callable shape. Independent mutations accepted `Files\\Contracts\\AttachableVisibility` as the Files executable handler with `method=doesNotExist`, accepted the real `RegisterFileSqlGuard` class with that nonexistent method, and accepted Identity's actual ability with `method=doesNotExist`. Require an actual executable listener class and an actual admissible method, with inherited methods resolved to their real declaration/owner; ability uses the same requirement. An interface declaration is useful for a binding abstract, not sufficient for a constructed event handler. Shared source remains pending, so these successful structural mutations are not evidence of production acceptance; they nevertheless prevent accepting the new typed contract as closed.

3. **Open common integration gate, not newly introduced Files defect.** Files uses lifecycle ledger descriptors for specialized retention/SQL registrations. The real registries are correct, but `CompositionTrace::snapshot()` currently omits `TenantSqlOwnerExemptionRegistry`; `LocalRetentionReaderRegistry` admits a reader class but does not independently check factory provider/source/hash against an exact composition callback descriptor. The Files provider's actual factory was resolved and checked in this review. Complete typed trace/callback reconciliation and stale/foreign factory negatives before final source/registration acceptance. The author's report already reserves this work for root integration.

No Major defect was found in the Files owner changes or the three-file tenant extraction itself. Owner probes and preservation checks below pass. Findings 1–2 were forwarded to root for common-author fixes; this report does not approve them by virtue of the passing legacy test suite.

## Exact diff and preservation

Reviewed Files changes: `Application/AttachFile.php`, `PublishFile.php`, `ResolveDownload.php`; `FilesServiceProvider.php`; `Infrastructure/Erasure/FileErasureHandler.php`; `Infrastructure/Lifecycle/AttachmentRetentionHoldReader.php`, `FileRetentionPolicy.php`; `Infrastructure/Registry/AttachableRegistryImpl.php`; `Infrastructure/Tenancy/FilesTenantSqlExemption.php`; new `Infrastructure/Composition/AttachmentOwnerAdmission.php`, `RegisterFileSqlGuard.php`; new `tests/a2-composition.php`; `architecture/composition/files.json`.

Technical extension: old `Modules/Platform/src/Domain/Models/BelongsToSchool.php`, `SchoolQueryBuilder.php`, `Infrastructure/Tenancy/BelongsToSchoolScope.php` removed; same FQNs under matching `packages/kernel/src/Platform/` paths. Trait and scope bytes are identical to HEAD. Builder diff removes only the three AuditLog-specific guards and the now-redundant generic `find()` wrapper. All generic school predicates, insert/bulk guards, scope stale-context checks and model fresh/refresh behavior remain in one implementation. New Platform-local `AuditQueryBuilder.php` and `AuditLog::newEloquentBuilder()` retain original append-only update/delete and full-AuditKey find rejection before SQL. Kernel has no AuditLog reference. `kernel.json`: original 42 entries unchanged, exactly three added, all 45 source hashes match. Composer diff adds exactly those three classmap paths, with no lock/package edit.

Fragment has 24 records, exact 27 unique original provider A1 IDs, no missing/extra IDs, and every record source hash matches. All 12 original contract bindings remain; four pending concrete records were added. Provider is active, pending executable bindings require exact abstract/concrete/lifetime/provider and named capabilities. Lazy lifecycle policies/erasures and reader descriptor, named event listener and console-only migrations are preserved. Declaration-only absent routes retain historical evidence.

Real scanner binding is unchanged `PendingByDefaultScanner`: missing/empty reason returns Pending; explicit nonempty string returns Skipped; no path produces Clean. Upload still explicitly writes Pending. Attachment type admission occurs before registry/action/retention SQL; `skipReason()` admission sits outside its broad catch, retaining exact unavailable exceptions. Its historical message-table/non-UUID early null paths perform no DB query. Callback admission uses actual reflection source path, artifact inventory membership and current SHA, rejects internal/foreign/stale callbacks before execution. Foreign class strings are inspected as metadata without class resolution. Same-owner duplicate, visibility, archive and named-reference behavior remains active.

Pending ResolveDownload/PublishFile constructors and executable methods guard before their original file query. Retention/erasure resolve their original foreign execution dependencies only after constructor admission; methods also guard constructor-bypass callers. Container hooks are additional protection. Exact Files SQL reader exemption is now additionally limited to `att_files`; statement/school-carrier grants remain false and platform directory read still requires the exact SQL and policy frame.

## Actual independent checks and literal outcomes

Used current `scripts/hybrid/artifacts.py::target_php` with this review's bounded writable output, read-only checkout/rootfs, pinned image `sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`, network none, no ports/DB services and owned Compose cleanup. Stage/current owner PHP, Files fragment and kernel manifest bytes were compared first: no `STAGE_DRIFT` output.

Actual invocation was `target_php([<root>/storage/hybrid/a2-files-owner-stage/Modules/Files/tests/a2-composition.php, '--require-foreign-absent'], <root>/storage/hybrid/a2-files-independent-review, {'FILES_A2_VENDOR_BASE':'/app/vendor','FILES_A2_PROCESS':<role>})`. Four distinct processes returned:

```text
http 0 98
worker 0 98
scheduler 0 98
console 0 98
```

These execute actual Kernel/Files providers, bindings, lazy registries, role-specific migration paths, ConnectionEstablished listener and installed SQL guard callback. Negatives include contract/concrete make, concrete build, direct new, alias/nested calls, constructor-bypass methods, registry/attachment/retention entrypoints, internal and stale-source callback registration. They invoke production owner methods rather than a fake early handler or standalone `requireCapability()`.

`target_php([<root>/scripts/hybrid/test-tenancy-kernel.php], <review output>)` returned exit 0:

```json
{"status":"PASS","php":"8.5.8","assertions":23,"resources":"in_memory_query_compilation_and_pretend_only_no_database","database_resolution_effects":0,"audit_builder":"Platform\\Domain\\Models\\AuditQueryBuilder"}
```

Original tenant insert/update/delete guards, blocked bulk operations, tenant predicates, stale scope and actual model builder selection were exercised. Valid SQL was compiled/pretended without resolving PDO; logging interpolation is the documented narrow grammar override, not substituted business results.

Independent extra target probe `extra-challenges.php` invoked real protected `Container::resolve($target, [], false)` through reflection for both interfaces, both actions and retention/erasure concretes. It returned `PASS`, PHP 8.5.8, **19 extra assertions**: all six yield their exact unavailable operation/owner with zero measured DB/foreign autoload. It also inspected actual registered SQL-exemption snapshot (exactly `Files\\Infrastructure\\Tenancy\\FilesTenantSqlExemption`), resolved the actual provider retention factory to `AttachmentRetentionHoldReader`, and invoked its foreign method before DB.

Independent target `candidate-reject.php` invoked actual dependency-free `edufy_runtime_preflight()` against a schema 0/quarantined fixture with matching files/http selection. Exit 0, PHP 8.5.8: `Runtime/process does not match the artifact.`, zero autoload functions. It proves production schema rejection, not complete candidate materialization/promotion.

`python3 scripts/hybrid/test-composition.py`: `Ran 33 tests in 5.012s`, `OK`. Additional in-memory compiler mutations: foreign pending binding concrete/abstract and foreign ability class correctly rejected with `Foreign executable class`; invented symbolic event, interface handler and nonexistent handler/ability methods were accepted as described above. No repository files were changed by those mutations. `git diff --check` returned exit 0 with empty output.

Author evidence index independently checked: 52 source hashes and 14 evidence hashes, `evidence_index_mismatches []`. Author literal commands were inspected separately: source scan is pending classification; structural compile passes; ordinary allow-pending CLI reports stale composition until shared integration. This review did not rerun the AST scanner or assert that all author's commands were rerun.

Review literal target output/Compose argv are retained in ignored `storage/hybrid/a2-files-independent-review/rerun-results.json` (SHA `e45926660eb1d1fe735fe78bf56231d35185df686d7b5e875d7a417dc82971b8`), `extra-results.json` (`fe1f795763c063b852b49621f627cc19703d3e8f89237a8548237f361320baa7`) and `candidate-results.json` (`32a10a35d79644a77feb517a175b0511e9b8bf9eb7f370ea531768766f02e68e`). Helper's own invocation directories contain resolved Compose configuration, output and cleanup logs.

## Independent source-gate detail recheck

Revised `A2-source-gate-detail.md` resolves the previous design blockers: explicit candidate materialization from pending canon; schema 0 quarantine rejected by ordinary production/verify; integrity-only pending check; unchanged PHP through promotion; proof-free build and subject; post-promotion external acceptance bundle; exact comparison against current canon. Exact omission whitelist is limited to top-level composition coverage/status, per-profile artifacts coverage/status, and proof on source-edge entries. Source/record/capability/package changes remain input. Subject includes all PHP, authoritative classmap/packages and selected process records; receipt/proof/JSON bundle is excluded. Stale canon and repeated promotion remain required negative tests.

Pending binding shape is now explicit, with provider/config still active or rejected. Unsupported container/job/event/FSM inert proofs continue to fail shared acceptance. Owner probes cannot stand in for the fixed trusted route/console harness or accept all vendor/generated dynamic sites. This revised **detail is acceptable for implementation**, independently of its now-implementing author. Clause 2's phrase “removed recursively” should be read under clause 5's exact location whitelist; replace that phrase during normal editing to avoid implying arbitrary recursive stripping. No source implementation/promotion acceptance is granted here.

## Decision and limits

Files owner implementation plus exact technical tenant extraction pass bounded independent review. Common typed additions require Findings 1–2 fixes and an independent recheck before checkpoint acceptance. Full source statuses stay pending.

The owner stage physically omits foreign module source at its selected base and uses the restricted owner/kernel loader, but reads unprojected vendor from the read-only checkout mounted outside that base. It is not a closed package artifact or production RuntimeApplication boot. Eight named effect fields do not mean complete observation: actual callback/execution-dependency traps are meaningful; generic constructor/serialization/network/dispatch instrumentation is still a common source-harness gate. No DB behavior, cold/cached matrix, 15 final trees/112 boots, K2/B3/B4 readiness or whole A2 completion is claimed. The old direct-construction erasure Feature test remains a documented B4 migration dependency; no DB test was run.
