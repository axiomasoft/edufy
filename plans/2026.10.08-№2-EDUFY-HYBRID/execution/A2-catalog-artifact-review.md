# A2 — independent compiler/artifact checkpoint review

2026-10-08. Read-only review of the compiler and artifact checkpoint, not the
whole A2 phase. Reviewer owns only this report. Cwd and Git root both verified
as `/home/vostrikov/projects/edufy`; inspected HEAD
`daf3a581b8a4e4eee276cbbe3846089ef2b73ed7`, with implementation in the current
uncommitted worktree. No neighboring project/package checkout was read.
Applied `quality:artifact-review` and `quality:code-review`.

## Findings

### R1 — Major: typed executable fields do not all receive class boundary validation

Location: `scripts/hybrid/composition.py:239–247`; required-field validation
at `170–217`. Freeze 1 requires unknown/nonexistent active targets and foreign
executable targets to be errors, and describes kind-specific typed fields.

Pure in-memory mutations of the real school fragment were accepted by
`compile_documents(strict=False)`:

- Active handler `event=Identity\\Infrastructure\\ForeignExecutableEvent`,
  with an otherwise owner-local `class` and valid owner source/hash.
- Active binding `abstract=Identity\\Infrastructure\\ForeignExecutablePort`,
  with an otherwise owner-local `concrete` and valid owner source/hash.
- The real school provider target changed to
  `SchoolOrg\\DefinitelyMissingProvider`; its source hash remained valid.

The validator checks `class/model/provider/concrete/action`, but omits the
typed `event/abstract` references. For the fields it does check, an owner
namespace is enough; it does not verify that the named active class exists.
Consequently structural compilation can publish a foreign typed reference or
a source/target mismatch as active. No foreign invocation or runtime exploit
was executed; later source/matrix gates may reject these inputs, but the
compiler's promised malformed-input gate does not.

Repair: define kind-specific reference semantics rather than a partial common
field set. Validate class-valued references against exact owner declarations,
reviewed kernel/contracts and selected package declarations without autoload.
Allow Laravel string binding/event keys only through explicit typed semantics;
do not apply an FQN rule indiscriminately to every string. Check provider
target/source declaration agreement, and add negative regressions for the
three accepted mutations above. Full PHP source coverage remains a separate
pending gate.

### R2 — Major: route path can escape its fragment's ownership boundary

Location: `scripts/hybrid/composition.py:219–227`;
`scripts/hybrid/artifacts.py:211–215`. Freeze 1 says canon paths are relative,
contain no `..`, and foreign executable targets are errors.

An otherwise valid active school route, with valid school provider source,
was accepted with either `path=../outside.php` or
`path=Modules/Identity/src/IdentityServiceProvider.php`. `path` is checked only
as a string for route/command records; the `local()` and ownership guards are
limited to config/migration. `refresh_manifest()` subsequently treats a
non-vendor route path as a shipping source. It will reject traversal in
`local()`, but it can place the foreign Identity file into school's generated
positive manifest before `prepare()` rejects it. The demonstrable consequence
is malformed accepted compiler output and a later artifact failure, not a
foreign file shipped successfully.

Repair: validate every executable path field using the same canonical path,
existence and owner/package consumer rules as `source`; resolve package paths
only against selected approved packages. Add traversal and foreign-module
route-path negatives to the compiler suite. Check command paths as well when
they have executable-path semantics.

### R3 — Minor: replacement reference can point outside the selected process

Location: `scripts/hybrid/composition.py:286–300`. A mutation marking the
school provider `replaced` with
`replacement_id=identity.provider.Identity` was accepted. The replacement
exists globally, but is absent from every school process; `depends_on` has
owner/process closure checks while `replacement_id` has only global existence.
The resulting ledger attributes replacement to an unavailable foreign record.
No current input uses this invalid replacement, and runtime execution of that
reference was not demonstrated.

Repair: require replacement targets to belong to the selected owner/shared
composition and applicable roles, with explicit acyclic replacement semantics.
Add foreign and role-mismatched replacement negatives.

## Bounded verdict

**After the addressed recheck below, compiler, artifact/package and Docker
contract checkpoints are accepted within the stated preparation boundary.** This
does not accept source closure, final trees, runtime readiness or the A2 phase.
R1–R3 above preserve the initial findings; all three were closed by independent
reproduction after the compiler author's repair. The initial verdict was
changes required for the compiler and bounded acceptance for artifact/package.

## Addressed compiler repair recheck

The reviewer reran `PYTHONDONTWRITEBYTECODE=1 python3
scripts/hybrid/test-composition.py`: first 32, then **33 tests PASS** after the
provider-source amendment. The final `--allow-pending` command exited 0 with
the unchanged 21/15/56/241, 40 attributed and 2046 pending counts. The final
strict command exited 1 with the same required coverage error.

The six original mutations were replayed independently against copied actual
JSON, rather than inferred from the author's tests. All now reject:
foreign binding abstract/event, foreign replacement, foreign route path,
traversal route path and nonexistent own provider. First recheck additionally
found that valid same-owner Contingent provider source could be substituted
for SchoolOrg's provider source. This was sent back to the author and fixed.
The final independent replay also rejects this substitution with
`Provider declaration/source mismatch`, and rejects a different existing
same-owner `provider` field with `Provider target/provider mismatch`.

R1 closes because class-valued handler events, binding abstracts and
deferred/when references now resolve actual declarations with owner/export/
package consumer guards; provider targets match their declaration source and
optional provider field. Arbitrary Laravel string binding keys remain allowed.
Exact kernel/contracts source descriptors are hash-checked, and their named
classes cannot fall back to alternate physical declarations. The resolver's
actual `App/Runtime` declarations are acceptable technical inputs at this
bounded checkpoint; complete source/dependency closure remains separately
pending and is not inferred from that admission.

R2 closes because executable path fields now receive canonical path,
existence, symlink and owner/package checks; non-migration paths must match
their hashed record source. Both route and command path negative subcases
pass. R3 closes because replacements now enforce selected owner/shared scope,
kind, executable disposition, process coverage and dependency/replacement
cycle checks.

Also inspected the changed callback guards: exact descriptor fields
`path,line,sha256`, current file/hash, valid line, same registering source,
required provider and named settings/attachment callback sets. Suite positive
cases preserve owner lazy bindings, declaration-only command records, nullable
attachment callbacks and settings records. These are structural checks, not
proof that a callback was executed or returned unavailable before an effect.

The compiler now requires `provider` for settings/attachment. At the final
replay, the fragment JSON schema still omitted that property from those two
required arrays. This is a bounded schema documentation inconsistency, sent to
root for alignment; compiler execution rejects missing providers. It does not
reopen R1–R3 or establish runtime readiness.

Final reviewed compiler SHA-256:
`1eb1aff17c351b11bf43b9a9aa9c45438e2d7e97b8c2ad0e8eee10bfe978a2f8`.
Final reviewed test SHA-256:
`a7be96dd04bcfe3ee74179ff8131131e8ee9e0a6e5e44b4b454ff84fe876938f`.
Schema at recheck remained
`a5ab6841b1ad7264653568f7040ecdfdc5d857d04ee8247fc03316e612fe8a71`.
The historical input hashes below are retained rather than overwritten.
The artifact implementation and concurrently authored source-coverage floor
were not re-reviewed by this addressed compiler recheck.

## Preserved artifact and completion limits

The real compiler output is correctly limited to 21 modules, 15 profiles,
56 process pairs and 241 records. Only 40/2086 A1 IDs are attributed; 2046
remain pending. Strict compilation exits 1 with
`A1 registration coverage incomplete: 2046/2086`, as required. The normalized
146 model names are an inventory projection, not complete native model
metadata/registration proof. Component checkpoints and partial inventory must
remain described as partial.

The actual artifact manifest contains 15 pending source statuses, 3107 exact
source-file entries and 82 pinned production package inputs. In-memory calls
to the real `prepare()` against these 15 actual manifest specifications,
with output operations mocked, all rejected at the pending source gate before
Composer/source export. No actual 15-tree build was performed in this review.

`verify()` currently checks supplied source edges and immutable proof bytes;
it does not establish complete reference coverage or semantic unavailable
invocation evidence (`artifacts.py:497–511`). This is explicitly disclosed in
`A2-artifact-report.md`; therefore it is an open gate, not a concealed claim
that this checkpoint provides semantic source proof. Keep every relevant
status pending until the separate source-coverage implementation is reviewed
and rejects missing edges, unclassified dynamic sites and forged/mismatched
invocation proof. Hashed arbitrary JSON and an `accepted` flag cannot discharge
that requirement. The concurrently authored source-coverage lane is outside
this review; this report does not accept its future changes.

## Package/artifact coverage

Reviewed graph projection uses Composer's locked repository matching for
require/provide/replace and record branch aliases, exact satisfier selection,
platform requirements and tooling exclusion. Derived root/lock preserve
selected package records, disable package discovery/plugins/scripts and
external repositories, and generate fresh installed metadata and authoritative
autoload. Finalize requires strict validate, a zero-operation install dry-run
and platform checks. The root lock diff changes only its content hash.

Immutable Git objects provide source bytes. Package receipts bind root lock,
record/tree/archive/member digests, with committed package-input pins checked
before materialization. Snapshot inputs come only from in-project vendor;
symlink/traversal checks precede package reads and archive extraction. Exact
foreign contracts are separately checked; file inventory rejects added files;
the verifier checks package sets, generated map paths/files and installed
package/virtual names. Source closure still depends on the pending gate above.

The retained `storage/hybrid/a2-tooling/checker-proof.json` was read, not rerun.
It explicitly says `fixture_only=true`, records 75 packages/6237 files, target
PHP 8.5.8 and Composer 2.10.2, successful Composer checks and rejection of
Identity User, Files File and extra storage PHP. It supports the reported
checker fixture checkpoint; it does not prove school bootstrap or final trees.
The reported deterministic repeat and full target lifecycle were not repeated.

Retained package receipt under `storage/hybrid/package-inputs` is ignored by
Git (`git check-ignore` confirmed this). These local blobs are usable local
inputs, not guaranteed inputs of a new checkout. A new accepted root-lock hash
needs a matching explicit receipt; no external-path fallback was found.

Docker application stage inherits the pinned source-free runtime and has one
application COPY from named `owner_artifact`; the image wrapper verifies the
tree before build and sources build instructions from the immutable revision.
Actual final OCI layer inspection, 15 images, SBOM and rollout remain D3.

Existing independent kernel/bootstrap evidence (134 target assertions and the
149/51 cache checks) was not repeated or expanded by this review. Owner source
admission, full model metadata, 112 cold/cached boots and B/C behavior remain
their respective gates.

## Commands actually executed

All checks were offline; no App/Laravel boot, DB, service/container lifecycle,
package install, snapshot, manifest refresh, Git mutation or implementation
edit was performed. Python imports used `PYTHONDONTWRITEBYTECODE=1` where
modules were imported. Only this review file was written.

```sh
pwd
git rev-parse --show-toplevel
git status --short
git rev-parse HEAD
PYTHONDONTWRITEBYTECODE=1 python3 scripts/hybrid/test-composition.py
PYTHONDONTWRITEBYTECODE=1 python3 scripts/hybrid/composition.py --allow-pending
PYTHONDONTWRITEBYTECODE=1 python3 scripts/hybrid/composition.py
php -l scripts/hybrid/composer-projection.php
git diff -- composer.json composer.lock
git check-ignore storage/hybrid/package-inputs/inputs-ff68bfbd54e4c4890b0fc08488154fc86a40cf7a03a4cb3dbf0e1f5d1d134871.json
```

Results: 22 tests PASS; draft regeneration exit 0 with the counts above;
strict compiler expected exit 1; PHP lint PASS. Targeted Python heredocs
imported `docker/tests/owner-artifact-contract.py` and called only
`static_checks()` (PASS, 3 negative Docker mutants, external defaults absent),
mutated copied JSON behind mocked `composition.read` (six accepted invalid
cases recorded in R1–R3), and called `prepare()` with mocked outputs/documents
(15 pending rejections, zero writes/Composer/boots). Path/archive/graph
fixture suites were not invoked, because they create local outputs. Additional
read-only commands were `cat`, `rg`, `wc -l`, `sed`, `nl -ba`, `sha256sum` and
an in-memory JSON count of actual manifests.

## Critical source identity

SHA-256 at review time; changes to these inputs require an addressed recheck.

| Input | SHA-256 |
|---|---|
| A2-batches-draft.md | `5be7dd5af253981cf9d16233da3e5323c1a66cf39e10d4e69276e9b64f10d72f` |
| A2-artifact-draft.md | `15abb116b5168b1960c8cf21e3373416f535ac26aeb2f597e3815f458d3bdf2e` |
| composition.py | `643d75346e981a28ce76a8c3c63a63aa941e12c59e071a6019eb54dbe48501a7` |
| composition.schema.json | `a5ab6841b1ad7264653568f7040ecdfdc5d857d04ee8247fc03316e612fe8a71` |
| test-composition.py | `32c24673c320fbe84dc6ada5f0cf33aeb295b47e622c8281923cc8df62d9eb5d` |
| artifacts.py | `0e0ed1d985af425a4f11d9aa8d16eaec003f9669c9509c63292b9b44f2fbc411` |
| composer-projection.php | `8c117dc3de3f142dba9f726a979ab95f11b407b2121d652cb96c811290663e3c` |
| manifests/composition.json | `95251712ab22d1f7ac6ac1b9bb2fafdb03022127863d32fbb31efdc1bef2a7a6` |
| manifests/artifacts.json | `22c4177350bcac7c45e7725470b4f9ec0e1f93bf34c96ca423ca589fdb94cab4` |
| manifests/kernel.json | `8570ad29875b3fc41ee860ed8cf37bfe87fcc7deefbc146cb66f59d4c922b03a` |
| manifests/contracts.json | `771765b037787de807d4c27050ff338e07506138f37dd47cc1326b27ca34c331` |
| manifests/packages.json | `61fa28802348236fb90f8641917d1a64d60ba6f284a37089c4965eb65e79aec9` |
| docker/php/Dockerfile | `3cde09b92119cca156a7d2972ae036cc56a37d980cc7cdb7c30a9672d7b81daa` |
| docker/tests/owner-artifact-contract.py | `6d48ca1d59c9f2b1540f900210880f9cdbe469288aa4e93b5957ddfbeaa5bb6b` |
| composer.json | `aeca82edd20361f0a9c7e6b4011dfc058aa636333e8624c4d1a423fa23a66a71` |
| composer.lock | `8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4` |
| checker-proof.json | `b27db567c717a778821dfc924802736dd7eea95b66971aa2d294822b67921354` |
