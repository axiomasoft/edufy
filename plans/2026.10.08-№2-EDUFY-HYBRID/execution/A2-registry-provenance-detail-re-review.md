# A2 registry provenance — independent detail re-review

2026-10-08. Reviewer: `cheap_registry_re_review`, separate from both detail
authors and the original reviewer. **MAJOR: the complete detail is not accepted
for implementation.** Two bounded corrections follow. The original review is
preserved. No production paths are granted by this review.

Verified cwd/Git root `/home/vostrikov/projects/edufy`, HEAD
`38fc28204f35deb57f3149916111edb298e954f3`, and clean status at entry. Read AGENTS,
ACTIVE, current status/handoff/contracts, third checkpoint/map, corrected detail,
original MAJOR review, and the exact APIs/source/schema/tooling required by 00c.
Only this review and `artifacts/A2/registry-detail-review/` were written. No
product edits, Composer mutation, network, DB/PDO/.env, Docker, other projects,
Swiss Knife Man/Insiders, source-pin refresh, commit, or status changes.

## MAJOR R1 — static SQL witness cannot observe the registering provider

Corrected detail lines 294–313 require `provider` to be the **actual registering
FQN**, and propose recovering it from a unique nonexecuting source witness at
snapshot time. The actual registry stores only `class => exemption object`
(`packages/kernel/src/Platform/Infrastructure/Tenancy/TenantSqlOwnerExemptionRegistry.php:17,21–27`);
`snapshot():31–36` retains only sorted class names. Neither register nor snapshot
reads RegistrationScope. The existing injected `$allowsClass` also ignores scope
(`packages/kernel/src/KernelServiceProvider.php:36–53,97`).

Two executions with identical immutable sources, class, selection, loaded
providers and final scope can register the same selected exemption under different
provider scopes, or outside a scope. They produce identical snapshots. Genuine
Files source at `Modules/Files/src/FilesServiceProvider.php:77` remains present in
every execution. A static witness authenticates the **declared** Files provider;
it does not identify which runtime provider registered the stored object. Looking
at loaded provider names or finding the unique declared call cannot recover this
lost information. Contingent has the same limitation at provider line 104.

Reproduction uses the actual SQL registry and RegistrationScope, actual contract
interfaces, and one method-throws sentinel object. Registering it with Files,
Contingent and null scopes gives the same class snapshot; all scopes unwind to
null. No actual owner object is constructed or owner method called. Receipt:
`artifacts/A2/registry-detail-review/mechanism-probe-receipt.json` (host PHP8.4.1,
exit0). This is an information-loss counterexample, not an attack claim about the
current immutable Files provider.

**Required bounded alternative for the detail author:** retain the public
`TenantSqlOwnerExemptions::register()` signature and sorted class snapshot, but
request root's explicit extension to the existing SQL registry production file
and SQL-only Kernel wiring. Proposed concrete protocol:

1. Add optional trusted constructor callbacks to the concrete registry only:
   `?Closure admitRegistration` returning an immutable descriptor for the actual
   class/current provider, and `?Closure onRegistered` publishing it to the
   application's CompositionTrace. Existing constructor argument `$allowsClass`
   remains; interface and owner provider call sites do not change.
2. Reject duplicate class **before callbacks**. Run the unchanged `$allowsClass`
   guard. On false/throw, stop with no descriptor or trace write. Then run the
   SQL-only admission callback: verify current non-null trusted provider,
   selected owner/process/provider, verified map/class/provider hashes, exact
   source witness, and valid matching lifecycle record when one exists. Missing
   Contingent lifecycle record is retained as null; invalid matching record throws.
   Admission failure stores neither object nor descriptor.
3. Store the object, then synchronously invoke the trusted onRegistered callback
   with that already validated immutable descriptor. If it throws, remove the
   just-added object and rethrow. The trace publication method must validate all
   inputs/duplicate conditions **before** one write and have no throwable operation
   after that write; therefore failure cannot leave orphan trace evidence. No
   owner code is invoked between admission and commit publication. After this
   callback returns, register has no remaining fallible operation.
4. CompositionTrace keeps committed descriptors keyed by registry instance/class,
   tied to the exact app/selection identity. No descriptor overwrite; later
   duplicate attempts cannot replace the first provider. Snapshot once if resolved,
   join each actual class to this committed descriptor, and freshly revalidate
   provider/process/map/source/witness/hash. Missing committed descriptor fails
   closed; a static witness alone must not fill it. Scope may now be null.
5. Add focused tests for duplicate under same/other/null scope, false/throwing
   guard, throwing admission, rejected publication with rollback, two application
   instances, successful registration then scope unwind, and immutable descriptor
   after copied source/receipt mutation. Each failure checks both registry state
   and trace state. A Kernel-only guard wrapper that publishes *before* the
   registry's duplicate check is insufficient; it observes an attempt.

Exact proposed additional production ownership is
`packages/kernel/src/Platform/Infrastructure/Tenancy/TenantSqlOwnerExemptionRegistry.php`
(constructor/private registration flow only), and extending existing
`packages/kernel/src/KernelServiceProvider.php` ownership to its SQL-only closure
and binding at line97. CompositionTrace owns the narrow commit store/publication
method and snapshot join. No new class/file, bootstrap, module/provider, general
registration interface, schema/receipt/manifest field is required. This is a
**proposal needing amended detail, independent review, and root grant**, not
permission to implement. If root declines this extension, keep the SQL provider
unobserved/pending; do not emit static attribution as observed provenance.

## MAJOR R2 — complete bounded witness grammar is still a dependency

The direction at corrected detail lines 69–115 fixes the original absent-reader
authority problem, but “balanced full ... expression nodes” is not a complete
accepted grammar. It leaves arrow expression termination, import cases,
enclosing-context rules and competing closure identification to implementation.
Lines 403–408 explicitly require these to be settled before implementation.
The current offline PhpParser entrypoint (`scripts/hybrid/source-scan.php:5–16,
321,345–347`) cannot supply a production API. Builtin TOKEN_PARSE succeeds on the
actual Files provider in the review probe; it supplies lexical tokens and PHP
syntax validation, not named argument/import/call linkage.

**Proposed exact bounded grammar to put into the amended detail:**

- Parse bytes with `token_get_all($bytes, TOKEN_PARSE)` into tokens with original
  offsets and start/end lines. Build matched delimiter pairs; tokenize comments
  as trivia and quoted/heredoc strings as opaque lexical regions, never scanning
  their text for calls. Interpolation delimiters must not alter PHP structural
  depth. Reject unsupported lexical forms in a candidate rather than guessing.
- Support one ordinary semicolon namespace and namespace-level ordinary class
  `use Name [as Alias] [, ...];`. Resolve fully qualified names directly,
  qualified/unqualified names through the first imported segment then namespace;
  optionally support `namespace\Name` explicitly, otherwise reject it. Reject
  group imports and function/const imports for candidate name resolution; reject
  duplicate case-insensitive aliases. Distinguish trait-use and Closure-use from
  namespace imports. No inheritance, runtime aliases or nearby-name inference.
- Select the exact named provider class and its directly declared `boot` method.
  Accept the whole register **statement** only at that method's direct statement
  depth; candidates inside strings/comments, nested closures/classes/functions,
  conditions or other expressions do not become witnesses.
- Retention receiver must consume exactly
  `$this -> app -> make ( ClassRef :: class ) -> register (` where resolved
  ClassRef is `Edufy\Kernel\Lifecycle\RetentionReaderRegistrar`. Exactly three
  unique named arguments `id`, `readerClass`, `factory`, in any order, optional
  final comma, then `) ;`. Reject positional/unknown/duplicate/unpacked args.
  Id is one constant quoted string token (decode PHP quoted escapes correctly or
  restrict to the existing escape-free ASCII id form); readerClass is exactly
  `ClassRef :: class`. Verify both against record/current supplied registration.
- Factory positive1 is exactly `fn () => $this -> app -> make ( ClassRef :: class )`
  with the same resolved reader FQN. Consume the entire arrow body and argument;
  no suffix operator, ternary, extra argument, nested producer or variable factory.
  Positive2 for static/capture boundary fixtures is an inline `[static] function`
  with empty parameter list, optional literal `use ([&] $variable, ...)`, optional
  simple ClassRef return type, and one fully balanced body block. TOKEN_PARSE
  validates its body syntax; body contents are trusted hashed owner source, not
  interpreted for behavior. Reject additional outer expression tokens. This
  supports the capture tests without inventing a general PHP expression parser.
- SQL receiver consumes the same exact `$this->app->make(ClassRef::class)` form,
  resolving to `Platform\Contracts\TenantSqlOwnerExemptions`, with exactly
  `register(exemption: new ClassRef [()],)` and statement terminator. No constructor
  arguments, anonymous class, variable receiver/target or suffix expression. This
  matches both actual provider lines77/104 without executing either.
- Retain full call and factory byte spans. Bind ReflectionFunction canonical file,
  start/end line pair and verified provider hash to **this call's** factory span.
  Enumerate all anonymous function/arrow expressions in the verified file; if any
  competing expression shares the reflection line pair, reject. Nested anonymous
  expression enumeration must not be skipped. Dynamic/variable/technical helper
  factories remain unsupported/pending and fail closed; no Kernel-prefix fallback.

Before acceptance the detail author must run a task-owned nonproduction parser
proof against actual Files and both SQL statements plus alias/FQN, comment/string
lookalikes, full balanced expression suffix, duplicate/named/unpacked/dynamic
arguments, nested context, nested anonymous expression and same-line ambiguity
cases. Check extracted FQNs/id/spans or the exact rejection reason. Current
review probe proves only TOKEN_PARSE availability and actual Files syntax; it
does **not** certify this parser. No parser package/new schema/path is needed for
the stated restricted grammar. Broader helper/arrow forms stay pending rather
than expanding this slice.

## Settled directions and loader mechanism

Lifecycle schema rejects `reader`/`class` (`composition.schema.json:1594–1742`,
`composition.py:16–24`); Files has neither (`architecture/composition/files.json:533–581`).
The exact source witness is the appropriate bounded replacement once R2 is
proven. Retention admission must precede `$allowsClass`, is_subclass_of and foreign
autoload. Public retention registrar API can stay unchanged. Real Files provider
binding at line74, trusted cached provider after scope unwind, stable descriptors,
exact application identity/verified ancestry, nested capture checks with a finite
depth limit, and no object-property traversal/methods are accepted requirements.

RuntimeSelection:9–28 provides receipt/selection, not a resolver. Authenticate
the exact `vendor/composer/autoload_classmap.php` full hash **before** its metadata
require; validate exact canonical inventoried target paths/hashes. The generated
authoritative map is backed by `artifacts.py:429–433,504–550` and
`composer-projection.php:156–175,211–215`. Mutable getClassMap/findFile is not
authority (`vendor/composer/ClassLoader.php:151–154,442–458`). Hash/source/witness
rejection must precede this require except for already authenticated generated
metadata after nonexecuting preliminary checks; no vendor/autoload.php fallback.

The exclusive loader window is feasible with existing PHP APIs. Settle its exact
algorithm as follows: save ordered callback values; check every unregister/register
result; install exactly one verified-map loader; direct require_once admitted
reader via unbound static closure; recursively authenticate loaded parent,
interfaces and traits (with a visited set), then class/subtype guard. Every loader
request must validate exact source/hash and selected owner/contract/Kernel/AppRuntime/
locked package authority before include; throw on unknown/foreign name, never
fallback. Already-loaded class aliases/file mismatches fail; internal declarations
need no file. After body verify stack contains exactly the controlled callback;
unexpected additions are an error. Finally unregister **all current callbacks**
and restore saved callbacks in the saved order/identity; verify equality. Nested
windows restore their parent controlled loader, then outer restores the original
stack. Return/store metadata only after successful restoration.

The isolated host experiment proves strict identity/order restoration on success,
exception and nested windows, zero foreign sentinel calls, and cleanup. It does
not prove the future source-authority loader or target PHP8.5 execution. Actual
dependency/map/hash and nested foreign declaration sentinels remain required
implementation verification after an accepted detail. Source hashes establish
current immutable bytes, not historical loaded opcodes; no wider sandbox claim.

SQL unresolved `null / resolved=false / entries=[]` vs resolved empty
`[] / true`, exactly one snapshot, class/path/full hash/module owner/current
process, Files valid exact record and Contingent null, invalid matching record
fail-closed, explicit disposition/capability and owner capability failure remain
accepted. Actual SQL methods are not called. The observed provider portion is
conditional on R1's committed evidence protocol.

## Next actionable dependency

One bounded detail amendment: adopt/prove R2's exact inline grammar and replace
SQL static-provider inference with R1's committed registration protocol, requesting
the one concrete SQL registry path plus SQL-only Kernel wiring extension. Return
those changes for independent re-review. Do not implement while the complete
detail is MAJOR. After acceptance, root grants exact production paths; then a
separate author implements, a separate reviewer checks the implementation, and
root refreshes pins. All15 source states, real15trees/112boots and A2/program
acceptance remain pending. No new audit, batch or unrelated parser work is needed.

Final verification: `git diff --check` passed. Root-owned status/fourth-batch and
Government planning changes appeared during review and were preserved; none were
written by this reviewer. Review artifacts are self-contained host experiments,
with exact argv, exits, stdout/stderr, source/probe hashes and cleanup retained.
