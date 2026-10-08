# A2 source symbols — bounded resolver detail

2026-10-08. Author: `cheap_symbol_resolver`. Independent detail review accepted
with the incorporated goto correction; no owner/source acceptance is implied.
Review: `A2-source-symbol-detail-review.md`. Initial `pwd` and Git
root are `/home/vostrikov/projects/edufy`; Git status clean; immutable HEAD
`cb4b28073e19a0feefbdbd2b18059e021adf270e`. No Swiss Knife Man/Insiders access.

## Exact interfaces and identity

Keep coverage's exact `{scanner,php_files,sites,classifications}` and site's
exact `{path,byte_span,token_kind,resolved_target,enclosing_symbol}` shapes.
Inventory/site counts and spans remain complete; changing targets legitimately
changes site IDs/digests. `scan(root, php='target', scratch=None)` uses fresh
native collection and an offline two-pass AST scan. Default scratch remains
compatible; this batch explicitly supplies its own scratch path. No product
autoload or source file execution collects declarations.

Add `source_symbols(root, php='target', scratch=None)` returning an authoritative
sidecar, NOT an owner-supplied gate input:

```
{schema_version:1, php_files:{path:sha256},
 functions:{normalized_name:[{name,path,sha256,byte_span,availability}]},
 constants:{normalized_name:[{name,path,sha256,byte_span,availability}]},
 runtime_producers:[{path,sha256,byte_span,mechanism}],
 lookups:{site_id:{symbol_kind,candidates,selected,status}}}
```

Functions use ASCII case-insensitive FQN keys. Constant namespace portions use
ASCII case-insensitive matching and terminal identifiers retain case. Entries
are lists: duplicates cannot silently overwrite each other. Availability values
are `file_compile_function`, `runtime_function`, `runtime_const`,
`runtime_define`; nested/conditional functions are runtime functions. Namespace
`const` statements are distinct from class/enum constants. `define()` literals
are potential runtime definitions, never guaranteed definitions. Unsupported
dynamic define/eval/include mechanisms are listed as runtime producers.

Lookups record ordered candidates (exact import/FQN/qualified/namespace-relative
one candidate; unimported namespace-unqualified function/constant namespace
then global), selected target or null, and status `native`, `same_file_function`,
`same_file_prior_const`, `exact_name_availability_pending`,
`namespace_availability_pending`, or `missing`. Binary names remain null.
Dynamic string callables use exact global/FQN spelling, never lexical imports.

Coverage scanner identity binds scanner bytes, installed parser bytes, native
collector bytes, and canonical native inventory. This catches changed native
symbols even when no individual site's spelling changes. Native collector still
returns exactly `{classes,functions,constants}` in a fresh process with only
Reflection/internal extension symbols and language literals; PHP version/image
are recorded separately in task evidence. Source sidecar hashes every PHP file,
including files with zero declarations. Gate recomputes rather than trusting
sidecar JSON or allowing an inventory input override.

## Resolution and availability rules

Use installed PHP-Parser NameResolver `replaceNodes=false`: `resolvedName`
captures FQN/import/qualified/relative exact names; its `namespacedName`
attribute on unresolved unqualified functions/constants captures the first
namespace candidate. Preserve true/false/null language literal handling.

For ordered fallback, an unconditional function declared in the calling file
is available when that file executes, including forward calls and function
bodies. Exactly one declaration is required. A potential namespace declaration
in any other file, or conditional/nested namespace declaration, blocks an
automatic global fallback: imported/shipped is not loaded. No class fallback.
If no namespace declaration exists in the complete static inventory, native
global fallback can resolve; otherwise unknown availability stays pending.
Global/source symbols in other files also stay pending until independently
audited file-load provenance is available. Composer autoload_files is useful
future load provenance, not permission to execute packages during collection.

For namespace/global const, only same-file top-level reference lexically after
a direct top-level const declaration gets `same_file_prior_const`. Function,
class declaration/default and nested execution contexts stay pending because
they can execute before that const statement. Do not treat const as a compile
function. Case-sensitive constant aliases remain parser-authoritative.
Independent detail review identified forward goto bypass: every file containing
any goto keeps source const availability pending until a later audited
must-execute analysis proves it. Pinned goto witness and forged source
classification negative are required. Review: `A2-source-symbol-detail-review.md`.

`resolved_target` continues to represent exact syntactic targets for imports,
FQNs/qualified names even if availability is pending; the gate still rejects
unavailable targets. An ambiguous namespace fallback has null target. Shared
gate gets fresh authoritative lookup/inventory; loading classification
`resolution:source` is allowed only for `same_file_function` or
`same_file_prior_const`. `resolution:internal` must agree with native lookup for
function/constant sites. Exact source path/hash/span and native identity are
therefore bound by existing recomputation and edge equality. Existing classmap,
include, alias, inert proof, source hash, callback and edge gates remain intact.

Dynamic declarations cannot be globally disproved by a static inventory. Native
fallback is a static closed projection result, not full runtime availability
proof: unsupported dynamic declaration/load producers are explicit pending
mechanisms and their own source sites remain unclosed. The whole staged gate
must continue to reject unknown sites; this batch cannot promote an owner.

Adding `source` to the coverage JSON schema's classification enum is a shared
interface gap: root authorization/coordination is required before that narrow
schema edit. No compiler/artifact-hook or ownership manifest edit is planned.

## Cases and literal validation

Pinned PHP 8.5.8 probes: namespace function shadows global even before its
definition; explicit function alias and group imports; FQN/qualified/relative
missing function does not fall back; conditional/nested declaration absent;
function calls case-insensitive; constant terminal identifier case-sensitive;
namespace const before/after statement; function body invoked before const;
class with familiar native function spelling does not fall back; class constant
does not populate namespace const inventory; literal dynamic callable ignores
imports. Use actual PHP outcomes to challenge AST results.

Narrow gate mutations: source bytes/declaration/span change, native inventory
or collector drift, forged source classification on conditional/unloaded
declaration, namespace shadow, missing unclassified site, extra edge, classmap
drift, callback hash drift. Keep reviewed original gate regressions.

Materialize actual quarantined `learning` candidate at immutable HEAD above,
with explicit package receipt
`storage/hybrid/source-coverage/packages/inputs-8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4.json`.
Output only `storage/hybrid/source-symbol-resolver/**` and
`artifacts/A2/source-symbol-resolver/**`. Existing pinned Compose helper creates
its own unavoidable invocation receipts; do not alter helper/Docker. Record
literal command/exit/output, SHA256 inventories, pre/post per-kind unknown
counts and remaining lookup/producer mechanisms. Compare historical full
fixture 5408 PHP / 140646 sites / 28400 unknown separately from actual owner
candidate; different projections must not be called identical acceptance.

No DB, product boot, commit/push, owner/runtime/kernel/Composer/status/root
manifest changes. Detail review precedes substantive implementation; independent
implementation review follows actual candidate scan. A2 and all source owners
remain pending; next audited batch is Composer/include/Container/dynamic
callback resolution with exact loaded-file and declaration provenance.

Primary research rechecked: [PHP name rules](https://www.php.net/manual/en/language.namespaces.rules.php),
[namespace fallback](https://www.php.net/manual/en/language.namespaces.fallback.php),
[function declaration availability](https://www.php.net/manual/en/functions.user-defined.php).
Installed NameResolver/NameContext source was read in Edufy only.
