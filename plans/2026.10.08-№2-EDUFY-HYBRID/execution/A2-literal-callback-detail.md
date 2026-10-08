# A2 literal function callbacks — bounded detail

2026-10-08. Author: `cheap_literal_callbacks`. Independent bounded detail review
PASS: `A2-literal-callback-detail-review.md`; implementation has not begun.
Initial cwd/Git root is
`/home/vostrikov/projects/edufy`; HEAD
`cf9f99867c2b81fe2bac60c9e0cea69dffff14b0`; existing untracked
`A2-small-profiles-detail.md` belongs to another author and is preserved.
Source pins at `d76222e99ce5cd8c1e165b69b5acc72621acbb26` remain separate
from HEAD. Every owner source state, A2 and whole program stay pending.

## API and identities

Keep coverage's exact `{scanner,php_files,sites,classifications}` and site's
exact `{path,byte_span,token_kind,resolved_target,enclosing_symbol}` shapes.
Add `literal_function_callback` sites for scalar function callbacks at their
original scalar byte spans. Existing physical sites remain present, including
backslash `string_target` sites; additive callback sites account explicitly for
the increased count. Original PHP bytes/path/span/kind/enclosing identities are
compared before/after, without pretending that different projections are equal.

Extend the authoritative, privately recomputed source-symbol sidecar with
`callbacks:{callback_site_id:descriptor}`. It is never an owner acceptance input.
The exact descriptor is:

```
{path,sha256,call_span,dispatcher_site_id,callback_site_id,
 dispatcher,spelling,string_site_id,disposition}
```

`call_span` binds the whole original FuncCall; `spelling` retains the decoded
literal without guessed lexical imports, namespace prefixes or targets.
`dispatcher` is the fresh native canonical function name or null.
`string_site_id` is the companion old backslash-string site ID or null.
`disposition` is `literal_function_lookup` or `pending_runtime_callback`;
neither spelling nor disposition is a caller-supplied accepted flag. Actual
callback target/status remains in the existing authoritative `lookups` map.
Descriptors bind the PHP hash, both sites and the exact original call; omitted
sites/edges still fail exact recomputation. The sidecar exact-key validator is
updated, with no coverage schema enum/shape expansion required.

Eligible dispatcher syntax is an actual named function invocation whose ordered
existing lookup selects fresh native `call_user_func` or
`call_user_func_array`. Imported dispatcher aliases are supported only through
the parser's exact resolved name and fresh native lookup. Namespace shadowing,
qualified missing dispatchers and conditional shadow availability cannot become
native dispatchers by basename. First-class callable construction, variable
dispatchers, forward_static_call variants and ambiguous/unpacked callback
arguments stay pending. The first batch supports only ordinary positional
callback argument zero; named callback arguments stay pending and have a pinned
semantic witness so they cannot silently disappear.
Exact dynamic literal dispatcher invocations such as
`('call_user_func')('strlen', 'x')` also retain an explicit pending producer;
their existing native dynamic-function lookup must not bypass callback analysis.

Only a UTF-8 scalar string with an exact PHP function-callable spelling is
eligible. Case-insensitive matching applies to function names, with at most one
leading namespace separator removed after pinned PHP confirms this semantics;
multiple leading separators, whitespace, NUL, empty, malformed/method strings
and unsupported bytes remain unresolved/pending. A literal callback always uses
one global/FQN candidate: `use function` aliases and lexical namespace fallback
never rewrite it. Same-file unconditional compile-function declarations may be
available even before their declaration; nested/conditional/duplicate/other-file
functions remain pending under the existing source lookup authority. A shipped
file or imported function does not prove when a declaring file was loaded.

## Producer disposition and gate behavior

Retain every original runtime producer record and add no synthetic closed
producer. A `runtime_callback` producer is allowed past its conservative floor
only when its exact path/hash/whole-call span matches one recomputed eligible
descriptor, whose dispatcher site is fresh native and whose callback lookup is
fresh native or exactly `same_file_function`. Its callback/dispatcher sites must
be actively classified with exact edges; `inert_body`, class aliases, classmap
or nonloading classifications cannot hide this mechanism. The preserved
backslash companion site gets function lookup semantics only through the exact
descriptor relation, not a broad string-target rule. Native/source lookup checks
remain enforced independently on every related site.

The existing `call_user_func('define', $name, 1)` producer regression remains
pending: forwarding to define or the already recognized runtime callback
dispatchers must not erase the original unaudited producer mechanism. This is
preservation of existing producer semantics, not a finite accepted target set.
No general callback-parameter, lifecycle, dispatch/effect or transitive native
behavior closure is claimed. Variable callbacks, arrays/object/method strings,
closures, late binding and foreign source admission remain pending. Unavailable
source callbacks reject before any product/target callback executes: collection
never loads product PHP, and verifying source availability is entirely offline.

Scanner identity continues to bind scanner/helper/parser/fixed internal
collector bytes and canonical fresh native inventory; changing any of these
invalidates prior coverage. Fixed runner and internal collector remain byte
identical, respectively SHA256
`e79e9ea2fe799f11b6a090f2f111ca2464a8c7a58e0b99e27ef8c9ffca0c47c6`
and `8d3ef3bda791ed5acfed1c74f5f1d9b2836cbe1b1e5da742bd3474ec9f7fc46e`.
No Container/FSM/job/kernel/runtime/bootstrap/Composer/manifest/status changes.

## Actual cases and negative challenges

Use pinned PHP 8.5.8 actual standalone probes for both dispatchers: native
`strlen`/case/one-leading-separator, same-file namespaced source function;
callback strings ignoring imported aliases and lexical namespace; native
dispatcher imported alias; namespace-shadow dispatcher; named callback argument;
malformed/multiple-separator strings; absent conditional/nested/other-file
callback. Effects witness records callback sentinel zero for unavailable PHP
invocation; offline gate witness also confirms no product execution. Probe code
is a fixture only and is never a proof-selected executable for admission.

Gate positives require exact native and exact same-file source target edges for
both dispatchers, including the preserved backslash companion. Negatives cover
unknown variable, callable array, class/method/closure and forward-static cases;
dynamic literal dispatcher with an otherwise untracked callback argument;
unavailable conditional/unloaded declaration forged as source; alias/source/native
forgeries; omitted callback/dispatcher/companion site or edge/classification;
wrong target/span/hash; changed scanner/helper/native/source/callback bytes;
producer forwarded to define/callback dispatcher; supported-case omission;
inert/nonloading/classmap admission attempted on callback. Existing 12 symbol,
13 coverage and 9 staged regressions remain intact, including native authority
for classes/functions/constants/aliases and all staged quarantine/proof negatives.

## Commands, outputs and remaining work

All own writes are narrow tooling/tests plus
`storage/hybrid/source-coverage/literal-callbacks/**` and
`artifacts/A2/literal-callbacks/**`. Existing pinned `target_php` helper owns its
unavoidable `storage/hybrid/a2-tooling/invocation-*` receipts. It enforces project
RO/rootfs RO, network none, bounded writable output and no DB/ports; no global
Docker listing. Target image digest is
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`.
No Swiss Knife Man skills/workflows/commands/protocols, Insiders, other projects,
commit or push.

Planned literal commands (actual argv/exit/stdout/stderr/SHA recorded afterward):

```
python3 scripts/hybrid/test-literal-callbacks.py --php target --scratch-root storage/hybrid/source-coverage/literal-callbacks/tests
python3 scripts/hybrid/test-source-symbols.py --php target --scratch-root storage/hybrid/source-coverage/literal-callbacks/symbols
python3 scripts/hybrid/test-source-coverage.py --php target --scratch-root storage/hybrid/source-coverage/literal-callbacks/coverage
python3 scripts/hybrid/test-staged-source-gate.py --framework --php target --scratch-root storage/hybrid/source-coverage/literal-callbacks/staged --evidence-root plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/literal-callbacks
python3 scripts/hybrid/artifacts.py candidate --revision cf9f99867c2b81fe2bac60c9e0cea69dffff14b0 --runtime learning --package-inputs storage/hybrid/source-coverage/packages/inputs-8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4.json --output storage/hybrid/source-coverage/literal-callbacks/candidate-learning --php target
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/literal-callbacks/rescan-candidate.py
```

Candidate command only follows exact immutable lock/receipt and root source-pin
verification; provenance failure is retained and not bypassed. Baseline/current
scans use the same newly materialized immutable projection. Historical learning
5466/141767/8779 and full-framework 5408/140646/8722 are comparison history only;
kernel moves mean they are not fresh current counts. Report all PHP bytes/sites,
added callback sites, null and pending lookup counts, producer dispositions,
native/source evidence and the expected remaining RED staged gate. Independent
implementation review and root integration follow; no real owner promotion.

Actual fresh Perplexity/raw primary-page reads and PHP8.5.8 standalone22-case
semantic witness are recorded in `research/A2-literal-callback-research.md` and
`artifacts/A2/literal-callbacks/php-callable-probe-command.json`: one leading
separator works; two fail; named dispatcher arguments work but stay pending in
this positional-only batch; forwarding define actually creates a constant.
Fresh primary references: [call_user_func](https://www.php.net/manual/en/function.call-user-func.php),
[call_user_func_array](https://www.php.net/manual/en/function.call-user-func-array.php),
[PHP callables](https://www.php.net/manual/en/language.types.callable.php).
