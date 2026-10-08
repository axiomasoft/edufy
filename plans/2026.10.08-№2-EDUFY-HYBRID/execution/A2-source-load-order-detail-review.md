# A2 source load order — independent detail review

2026-10-09. Reviewer `cheap_source_load_detail_review`; **changes required:
one demonstrated MAJOR before implementation grant**. This is a detail review,
not implementation acceptance or owner/source GREEN.

Verified Edufy cwd/Git root and HEAD `38fc28204f35deb57f3149916111edb298e954f3`;
preserved unrelated worktree changes. Authority: AGENTS, ACTIVE, active status,
handoff/contracts/current A2 execution and fourth map; reviewed the detail and
its three evidence JSONs against actual scanner/symbol/verifier/helper sources.
No SKILL.md, Swiss workflow, foreign project, global Docker listing, DB, product
autoload/bootstrap execution or commit. Only review-owned paths and the existing
target helper's invocation receipts were written.

## MAJOR SL-D1 — anchored source bytes do not prove the PHP file loader

The proposed prior-load rule requires exact anchored path/hash, a direct earlier
include statement and a unique unconditional declaration. It does not constrain
the loader state established by preceding executable code. On pinned PHP8.5.8,
`stream_wrapper_unregister('file')` followed by a custom file wrapper makes an
ordinary `require __DIR__.'/compile-target.php'` successfully execute different
bytes. The intended on-disk file and its hash are unchanged; its unconditional
function is absent. A later direct file-scope call, outside try/branch/body,
fails with Error/exit255. The existing target AST scanner confirms the exact
include and compile declaration, so the proposed path/order criteria alone
would manufacture availability. Evidence:
`artifacts/A2/source-load-detail-review/wrapper-challenge-result.json` and
`counterexample-ast.json`; this is a standalone counterexample, not gate proof.

Required bounded correction: explicitly bind the new rule to independently
audited unchanged file-loader state and reject this mutation/unknown effectful
prefix or upstream load state. Derive the restriction privately from source and
the existing trusted target/startup authority; a caller flag, accepted annotation,
load list or proof JSON cannot establish it. Keep arbitrary prior execution
pending unless an audited effect protocol covers it. The first real entrypoint
cases can remain the scope: their visible prefixes are imports plus the exact
native `define('LARAVEL_START', microtime(true))` in public/index, and imports in
bootstrap/app. No bootstrap execution/discovery is needed to inspect those ASTs.
Add the direct wrapper counterexample to the scoped suite. This asks for a narrow
eligibility correction, not general conditional-helper execution or an effect
executor rewrite.

## Accepted foundations and concrete progress

- Composer ordered metadata is useful provenance only. Actual generated
  getLoader caches its loader before eager files and marks the global identifier
  before require. Preseed/reentrancy receipts support keeping all loaded-state
  and conditional-helper claims pending. Independently checked all four fixture
  metadata hashes and all28 eager source hashes against existing bytes.
- The new witness has real immutable learning inputs: public/index.php,
  bootstrap/app.php and bootstrap/runtime.php match HEAD bytes and learning
  manifest pins. Historical actual candidate AST has two pending
  edufy_runtime_preflight calls and one unique compile declaration in runtime.php;
  both earlier loads are genuine source cases. Historical counts are not fresh
  candidate counts. Record fresh exact pre/post candidate/site deltas after grant.
- Existing name resolver/native precedence/namespace-shadow blocking must remain;
  choose only one FQN entry in the complete inventory. A function file may contain
  several different compile functions, as runtime.php does. Uniqueness means the
  selected FQN has one declaration, not that the file contains one function.
- Direct same-list ordering is a reasonable conservative floor with explicit
  ancestry/default/attribute/body exclusion and caller goto rejection. Exits or
  fatal redeclarations can make the later site unreachable; they do not establish
  conditional functions. Once skipping a successfully compiled file preserves
  its unconditional function; runtime return/throw/eager effects do not prove
  broader startup success. Target side effects still require ordinary whole-site
  coverage; the availability witness cannot close target producers.
- Keep include raw spelling/site identities. Validate original path traversal
  components as well as the normalized path: `symlink/../target` must not become
  a witness by canceling the symlink before checking. Missing/escaped/variable/
  include_path/URI paths stay pending; every accepted edge uses private canonical
  target/hash relation without relaxing safe_relative.
- Existing verifier rescans, exact coverage/classification/edge inventories,
  native collector, callback dispatcher/companion active checks, fixed runner
  rejection and file-based UTF8/hash capture are compatible with a private
  load_order sidecar. If a new offline helper is introduced, its bytes must enter
  scanner identity; retaining only the old helper digest would miss its drift.

No second demonstrated blocker. Preserve the proposed exact scope in common
scanner/symbol/verifier plus narrow offline helper/scoped tests; no owner,
Composer projection, runtime, runner or public coverage-schema bypass. Revise
SL-D1, independently re-review that correction, then implement and independently
verify actual candidate deltas and the existing regressions. All15 owner/source
states and A2 remain pending.

Additional bookkeeping:
`artifacts/A2/source-load-detail-review/review-observations.json` records source
pins, historical exact sites, metadata checks and reviewed common code hashes.
