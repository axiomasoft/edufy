# A2 registry final detail — independent review

2026-10-09. Reviewer `cheap_government_owner`, separate from final detail author.
**Current verdict after the correction recheck below: detail PASS for the exact
four-path implementation scope; production/runtime acceptance remains pending.**
The original RED review and receipts are retained below without replacement.
**MAJOR: complete detail remains held for implementation on one reproduced R2
context defect. R1's corrected commit-provenance direction is accepted as detail,
with runtime implementation verification still required.**

Scope: stable `A2-registry-provenance-detail.md`, final author report/parser proof,
retained independent R1/R2 MAJORs and actual Kernel/SQL/retention/trace/provider
sources. Only this new review and `artifacts/A2/registry-final-detail-review/`
were written; generated inert test fixtures use bounded
`storage/hybrid/registry-final-detail-review/`. No Government/product/Kernel/
runtime/shared manifest/Composer/source-gate edit, SKILL read, DB/.env, network,
other project, global Docker inventory, commit or pin refresh occurred.

## MAJOR R2 — alternative-syntax bodies become direct/top-level witnesses

The detail requires the provider to be an ordinary top-level named class and
the register statement to occur directly in its boot body. The proof parser's
`extract()` skips paired `()[]{}` but does not recognize alternative-syntax
`if: ... endif;`, `foreach: ... endforeach;`, `while: ... endwhile;`,
`for: ... endfor;`, `switch: ... endswitch;` or `declare: ... enddeclare;`.
Its boot walker resets `statementStart=true` after every semicolon, including
ones inside those bodies. Its file walker sees the nested class token as an
ordinary top-level provider. This is a false authority result, not merely an
unsupported form conservatively rejected.

One retained minimal counterexample is:

```php
public function boot() {
    if (false):
        null;
        $this->app->make(\Platform\Contracts\TenantSqlOwnerExemptions::class)
            ->register(exemption: new \Files\Infrastructure\Tenancy\FilesTenantSqlExemption);
    endif;
}
```

Both the SQL statement and the analogous retention statement receive a full
witness. The call is unreachable and inside a control body. An alternative
`if (false): class FilesServiceProvider { ... } endif;` similarly supplies a
provider-class witness even though it is conditional. The corrected protocol
should reject these before such source metadata is used as admission authority.
This does not claim that either current real provider contains these forms.

Independent host PHP8.4.1 and digest-pinned target PHP8.5.8 reproduced **16 false
acceptances** among **34 source fixtures**, plus two independent reflection
cases. Both runs exit0 as reporting harnesses and have empty stderr and zero
foreign autoload calls; **exit0 is not a passing parser review**. Fixtures cover
alternative if/elseif/foreach/while/for/switch boot contexts, conditional and
declare provider contexts, for both retention and SQL. Braced controls/providers
reject as expected. Direct statements, qualified shadows, wrong id/reader,
duplicate id, another id alongside the requested id, nested anonymous ambiguity,
strings/interpolation, ordinary declarations and union-return rejection were
also independently checked. The inert reflection fixture has two distinct real
registration factories: the requested id's Closure binds, the other id's Closure
fails `reflection-span`. Actual Files/Contingent bytes are tokenized separately;
their real FQNs and byte spans match the author's retained witnesses.

Durable evidence: `artifacts/A2/registry-final-detail-review/host-receipt.json`,
`target-receipt.json`, `adversarial-proof.php`, `run-review.py`, exact copied
`parser-under-review.php` and `counterexamples/`. Receipts retain fixture/source/
runner/tooling hashes, extracted spans, expected and actual outcomes/reasons,
exact PHP argv, target invocation override and owned cleanup. The copied parser
has identical bytes to the stable author parser; no author proof path was edited.

**Required bounded correction:** explicitly reject every unsupported
alternative-syntax control form in code before collecting any witness, or fully
track its nesting and consume its whole body. The first option can remain within
the existing restricted grammar; no general PHP parser or new package is needed.
Guard all relevant token families, including ENDFOR and ENDDECLARE, and keep
strings/comments opaque. Declare that failure reason in the grammar. Rerun the
author's current positives/rejections and these independently retained 16 cases
on target. Re-review the changed bytes before granting implementation.

## R1 — corrected observed SQL commit protocol is concrete

The earlier lost-provider counterexample is addressed by actual trusted scope
capture during admission and immutable committed evidence at successful register.
Optional concrete constructor hooks preserve public SQL register/sorted snapshot.
Both hooks or neither is explicit; Kernel supplies both. Duplicate and private
reentry checks precede callbacks; unchanged allowsClass precedes admission;
admission publishes nothing; object storage precedes synchronous publication;
publication failure rolls object storage back. The publisher builds/validates
its new descriptor value before one private WeakMap assignment, with no fallible
work after it. Exact registry/app/selection identities prevent borrowing evidence
across applications. Later trace takes one actual class snapshot, requires exact
class-set equality to commits and revalidates immutable source/process/provider/
record/map/witness rather than reconstructing lost provenance from static source.

No separate remaining contradiction was found in this **detail protocol**.
None of this is implemented or exercised by the parser proof. Runtime tests must
still check callback counts and both states on same/other/null duplicate scopes,
reentry from guard/admission/publication, false/throw guards, throwing admission,
publication rejection/rollback, successful scope unwind, legacy missing commits,
distinct app/registry identities and mutation. Throwable owner exemption methods
must stay uncalled. Existing Files valid lifecycle record and Contingent null
record semantics remain explicit; invalid matching record must fail closed.

The four requested eventual production paths remain appropriately narrow:
LocalRetentionReaderRegistry; retention/SQL-only KernelServiceProvider wiring;
specialized CompositionTrace helpers/store; and concrete
TenantSqlOwnerExemptionRegistry constructor/private register flow. Shared
allowsClass, public interfaces, sorted snapshot, modules/providers/manifest/schema/
receipt/Composer stay outside the grant. This review gives **no whole-detail
implementation acceptance** while R2 is MAJOR; root grants paths only after the
bounded parser correction is independently accepted.

## Settled source/loader direction and limits

The final detail keeps nonexecuting exact record/provider/factory source witness
checks before executable classmap metadata require, then authenticated generated
map/path/full-source authority. Mutable Composer loader maps/findFile are not an
authority. Exact declaration hashes and canonical inventory paths precede
reader/dependency includes; already-loaded aliases or foreign declaration files
reject. Exclusive verified loader windows save/restore strict SPL identities and
order on success/failure/nesting; admitted metadata is returned only after
successful restoration. Unknown dynamic/helper factories remain unsupported.

Reflection binding is scoped to this call's full source hash/span/line pair,
with all nested anonymous expressions enumerated for ambiguity. Factory
application binding uses exact app identity and verified scope ancestry, not an
AppRuntime namespace grant. Scalar/array/object/Closure captures are source-
checked without property/method/serialization traversal; by-reference values
revalidate before resolve. Immutable admission snapshots cannot refresh changed
source/receipt hashes. These requirements still need actual implementation/
loader/capture tests. The R2 context defect prevents certifying the complete
source-authority boundary now.

Target review uses existing `target_php`: resolved Compose configuration is
validated before its owned start for read-only/no-network/no-ports/bounded mounts;
the project tooling YAML pins image
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`.
Only generated ReviewFiles capture fixture executes; product providers are
tokenized, not booted. No business SQL/network or full source-gate/tree/112-boot
claim is made. Exact commands are reproducible through the review runner's
`host` and `target` arguments. Whitespace and source-hash checks are retained
in `review-checks.json`. A2/all15 source/C2/whole program remain pending.

## Correction recheck addendum — bounded detail PASS

2026-10-09. Reviewed the stable mechanical correction, correction report and
amended grammar independently. Corrected parser SHA256
`2221c7b9f0d6213d23edead010e71ebf70d09c514210e1a3e93ad278b889735a`.
Original RED parser SHA256
`261e42f929c2ff87ef91385dcf7538b1008c77d23565a8a2b31c5fe356ff2bd6` is retained as
`original-red-parser.php`, along with original proof/runner, host/target receipts,
review-checks and 16 counterexamples. The source delta is precisely a token-ID
guard for T_ENDIF/T_ENDFOR/T_ENDFOREACH/T_ENDWHILE/T_ENDSWITCH/T_ENDDECLARE in
the lexer, after the opaque-region continuation and before witness collection.
It rejects a whole verified source conservatively with exact reason
`unsupported-alternative-syntax`; this is explicit in the amended detail.

Independently reran the **original 34 own source fixtures**, plus **eight new
declare/opaque-token cases**, and both distinct-id reflection bindings on
host PHP8.4.1 and pinned target PHP8.5.8: **42/42 source expectations and 2/2
reflection expectations met on each**, exit0, stderr empty, foreign autoload0.
All 16 original false acceptances now reject with the exact required reason.
New checks cover alternative declare in direct boot and an unrelated method
(whole-file conservative rejection), braced declare before a valid direct call,
and terminal words in constant strings/comments/nowdoc/interpolated strings/
backticks. The latter stay opaque and do not spuriously reject the real witness.
Actual Files/Contingent source witness hashes/FQNs/spans and braced/direct positives
remain intact. Generated inert fixture alone executes; no actual product provider,
owner construction/method or DB/network path runs.

Distinct evidence: `recheck-host-receipt.json`, `recheck-target-receipt.json`,
`parser-corrected-under-review.php`, `recheck-checks.json`; corrected generated
fixtures are in bounded `storage/hybrid/registry-final-detail-review/recheck/`.
Reproduce with review-owned runner `host recheck` / `target recheck`. Isolation is
validated before owned start by target_php; fixed hashed tooling YAML pins the
image, network none/read-only/no ports, bounded mounts and owned cleanup persist.
Author correction's 77-case replay was read as separate evidence; the counts
above describe my own independent execution, not a claim to have rerun their suite.

This closes the concrete R2 detail MAJOR. R1's trusted committed SQL scope protocol
already passed the source review above; no further detail blocker remains.
**Accepted for root's exact implementation grant only:**

- `packages/kernel/src/Lifecycle/LocalRetentionReaderRegistry.php` admission/cache/
  revalidation and source metadata.
- `packages/kernel/src/KernelServiceProvider.php` retention-specific and SQL-only
  trusted admission/publication closures and bindings; shared allowsClass and other
  registrar wiring unchanged.
- `app/Runtime/CompositionTrace.php` specialized SQL commit WeakMap/publication/
  single-snapshot join and narrow private witness/source helpers.
- `packages/kernel/src/Platform/Infrastructure/Tenancy/TenantSqlOwnerExemptionRegistry.php`
  optional trusted constructor hooks and private duplicate-first/reentry/rollback
  register flow; public interface/register/sorted snapshot unchanged.

The planned focused registry test file and retention constructor fixture edits
remain as detailed; no module/provider/schema/receipt/manifest/Composer/bootstrap
permission is inferred. Root must issue the grant. Separate implementation review
must prove actual app/provider/classmap/source/autoload ordering, duplicate/reentry/
rollback/trace atomicity, capture/cache/factory and loader restoration cases. This
PASS admits the corrected bounded detail; it does not claim those mechanisms are
implemented, whole-source accepted,15 artifacts built,112 boots passed or A2 done.
