# 00c — Registry provenance: independent detail re-review, then bounded handoff

Copy this task to the next cheap model. This is the next handoff, not permission
to start implementation. Work only `/home/vostrikov/projects/edufy`; verify
`pwd`, `git rev-parse --show-toplevel`, `git status --short`, `git rev-parse HEAD`.
Preserve unrelated dirty edits. No Swiss Knife Man skills/workflows/commands,
Insiders, other projects, global Docker metadata, database, PDO, `.env`, dev
Compose, network, Composer mutation, commit or push. Do not change whole-program
status or claim A2 acceptance. All15 source statuses and real15trees/112boots
remain pending.

Read in this order:

1. `AGENTS.md`, `plans/ACTIVE.md`, active plan `status.json`, `handoff.md`,
   `contracts.md` and current A2 checkpoint/third-batch map.
2. `execution/A2-registry-provenance-detail.md` (corrected detail) and
   `execution/A2-registry-provenance-detail-review.md` (historical MAJOR review).
3. Actual APIs: `app/Runtime/{RuntimeSelection,CompositionManifest,
   RegistrationScope,RuntimeApplication,CompositionTrace}.php`,
   `bootstrap/runtime.php`, `packages/kernel/src/KernelServiceProvider.php`,
   `packages/kernel/src/Lifecycle/{LocalRetentionReaderRegistry,
   RetentionReaderRegistrar}.php`,
   `packages/kernel/src/Platform/Infrastructure/Tenancy/TenantSqlOwnerExemptionRegistry.php`.
4. Exact declarations: `architecture/composition/files.json:533–581`, current
   `architecture/composition/school.json`, `Modules/Files/src/FilesServiceProvider.php:69–77`,
   `Modules/Contingent/src/ContingentServiceProvider.php:104`, actual reader and
   two SQL exemption declaration files named by these registrations.
5. Nonautoload authority: `scripts/hybrid/composition.py:16–24`, lifecycle
   branch `scripts/hybrid/composition.schema.json:1594–1742`,
   `scripts/hybrid/artifacts.py:429–433,504–550`,
   `scripts/hybrid/composer-projection.php:156–175,211–215`,
   `vendor/composer/ClassLoader.php:151–154,442–458`,
   `scripts/hybrid/source-scan.php:5–16,321,345–347` (offline parser only),
   `scripts/hybrid/test-kernel.php` retention section.

First obtain an **independent detail re-review**, by a separate cheap-model
reviewer/session. This prompt explicitly authorizes delegation for that review
only if available; do not self-certify it. Preserve historical review; write a
new `execution/A2-registry-provenance-detail-re-review.md` with exact findings,
source lines and dependency decisions. During this step only detail/re-review
and task-owned planning evidence may change. Report remaining MAJOR/dependencies
and return a handoff; no implementation until re-review accepts the complete
mechanisms and root grants exact production paths.

Reviewer must settle these concrete dependencies:

- Actual lifecycle schema forbids class/reader. Files record has neither. No
  narrow Files JSON addition, fixture-only authority, model reinterpretation or
  new schema/receipt field. Proposed alternative is an exact nonexecuting PHP
  source witness: complete registrar receiver/call, provider enclosing class,
  named literal id, resolved exact readerClass, factory expression byte span and
  reflection file/start/end from the **same** call, verified provider source hash
  equal to composition and artifact. Generic lifecycle id is insufficient.
- `token_get_all(..., TOKEN_PARSE)` exists; the proposed bounded witness grammar
  does not yet exist. Independently verify import/FQN resolution, full balanced
  expression consumption, comments/string lookalikes, duplicate/unpacked/dynamic
  arguments and same-line ambiguity rejection. No regex approximation or nearby
  class text. Runtime dev PhpParser integration is outside scope. Technical helper
  factories need a complete accepted linkage grammar; otherwise fail closed and
  keep that positive pending. If a new parser package/path/schema is necessary,
  stop and report dependency instead of implementing around it.
- RuntimeSelection exposes receipt, no class resolver/loader. Exact artifact
  `vendor/composer/autoload_classmap.php` must be full-hash authenticated before
  metadata require; its exact canonical paths/full source hashes are authority.
  Mutable Composer loader maps, namespace checks and `findFile()` are insufficient.
  Provenance/source/witness rejection precedes allowsClass/is_subclass_of/foreign
  autoload. Review bounded exclusive loader window: remove other loaders without
  invoking them; directly include only admitted reader; transitive map/hash checks;
  loaded dependency/source checks; no fallback; original callbacks restored in
  exact order/identity in finally; verify success, exception and nested request.
- Resolve after boot with scope=null must revalidate cached trusted provider,
  record/process, map/source/witness/hash before executable lookup or factory.
  Preserve bound Files provider and exact application identity scope/ancestor
  exception; foreign rebinding/captures stay rejected. No object property traversal,
  serialization, debug methods, constructors or owner method execution in admission.
- SQL registry snapshot once if resolved, explicit null/false/[] when unresolved,
  distinct []/true when resolved empty. Trace actual class, module owner, source,
  full hash, observed provider and provider source witness, actual process. Valid
  record needs exact class target/provider/current enabled process/source hash.
  Absent Contingent record stays null with entry visible; invalid matching record
  fails closed. Never construct/query exemptions or resolve an absent registry.
  Pending disposition/capability and owner capability failure stay explicit.

Potential future implementation scope **only after accepted re-review and root
grant**:

- `packages/kernel/src/Lifecycle/LocalRetentionReaderRegistry.php` admission order,
  cached descriptor and revalidation; public registrar API unchanged.
- `packages/kernel/src/KernelServiceProvider.php` retention-only closure/wiring;
  keep shared allowsClass and unrelated registrars unchanged.
- `app/Runtime/CompositionTrace.php` SQL snapshot/evidence only; no SQL registry
  API change, no bootstrap/module/provider/compiler/schema/Composer/manifests edit.
- New `scripts/hybrid/test-registry-provenance.php`, task-owned fixtures only in
  `storage/hybrid/registry-provenance/`; existing retention constructor calls in
  `scripts/hybrid/test-kernel.php`; own execution report/reviews and
  `artifacts/A2/registry-provenance/`. No new Kernel production class/file.

After the gates, verification must assert reasons/counters, not arbitrary failure:

- Positive real Files record/source/factory with initially unloaded reader; all
  http/worker/scheduler/console roles; lazy register/snapshot; post-boot scope null;
  one explicit resolve; actual capability failure if present stays pending.
- Wrong valid selected reader under genuine id, wrong enabled lifecycle target,
  missing/inactive/wrong-provider/wrong-source record, forged same-line factory,
  missing/stale/foreign classmap/source hash, selected-namespace foreign autoload
  sentinel and nested-dependency foreign sentinel. Assert provenance rejection,
  unchanged snapshot, zero factory/constructor/container/foreign-autoload effects.
- Eval/internal/foreign/prefix-sibling factories; foreign scope/binding; nested
  captured object/Closure, by-reference scalar replaced by foreign object, depth/
  cycles. Exact application identity permitted, unrelated bound scope rejected.
- Stable cached metadata after changing **copied fixture** source or receipt hash;
  resolve rejects before body. Do not mutate real source or broad runtime receipt.
- Actual Files and Contingent SQL snapshots with owner/provider/source/process;
  Files valid record, Contingent null. Every-method-throws exemption sentinel;
  unresolved vs resolved empty; forged/stale class; invalid matching record;
  no bypass methods, owner query or foreign reflection/autoload.
- Duplicate/subtype/wrong return regressions, exact loader restoration on all
  exits, scoped `php scripts/hybrid/test-registry-provenance.php` and
  `php scripts/hybrid/test-kernel.php` host checks where host syntax supports them,
  then target PHP8.5 checks through existing `artifacts.py::target_php`.

Inspect target_php's actual signature before invoking; use only task-owned output
under `storage/hybrid/registry-provenance/`, no Docker inventory. Existing pinned
PHP8.5.8 image digest:
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`.
Source/rootfs read-only, network none, no ports/DB, bounded output, task-specific
compose down. Retain argv/exits/stdout/stderr/source/tool/fixture hashes, effects,
PHP version/image digest and cleanup. These tests prove a bounded non-DB admission
and trace boundary; they do not prove hold facts, SQL behavior, full runtime call
trace, historical loaded opcodes, source-gate acceptance or whole A2.

End current handoff with exact accepted/rejected dependencies and the next cheap
model task. Following implementation will require a separate independent final
implementation review and root source-pin refresh; stale Kernel pins must not be
silently updated by this lane. Do not start another batch in this checkpoint.
