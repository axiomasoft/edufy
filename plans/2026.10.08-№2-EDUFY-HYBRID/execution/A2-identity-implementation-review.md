# A2 Identity — independent implementation/security review

2026-10-08. Scope: Edufy only; `pwd`, Git root and dirty status checked first.
Read ACTIVE/status/handoff, accepted A2 Freeze 1 and §5/§7, Identity detail/report,
cheap-batch detail review, actual Identity diff, 13 SchoolOrg moves, fragment and
real package/provider/container sources. Source code, Git and author receipts
were not edited. Only this report and ignored bounded task output were written.

**Bounded result: one demonstrated Major repaired and independently rechecked;
no remaining demonstrated owner defect in this inspected scope.** Final
project-only acceptance requires the additional reviewer assigned by root.
This is bounded owner evidence, not common compiler/source-gate acceptance,
final artifact acceptance, the cached matrix or completion of A2.

## ID-I1 — Major: direct Container::build resolves ports before admission

Initial locations: `Modules/Identity/src/IdentityServiceProvider.php:78`,
`:109`, `:117`, `:133`, `:141`; constructor signatures at
`Application/Authorization/AuditedContingentRead.php:15`,
`Application/Users/MergeDuplicateAccounts.php:21`,
`Application/Onboarding/SettingsSchoolOnboardingService.php:19`,
`Application/Consents/AppendOnlyConsentService.php:24`,
`Application/Consents/PrivacyReviewAuthorizer.php:16` (relative to Identity src).

Laravel `Container::getClosure():404` uses `resolve(..., raiseEvents:false)`;
the new exact concrete factories correctly repair that path. However,
`Container::build():1131` reflects constructor parameters directly and calls
`resolveDependencies()` before constructing the class. It does not run the
binding factory or beforeResolving hook. Public method admission is too late
for eager port resolution.

Independent target challenge, after the real provider/package boot and normal
117/26 HTTP checks, invoked actual `$app->build($class)` with the existing
throwing AuditPort binding and an additional throwing SettingsPort binding:

| Class | Observed result before method invocation |
|---|---|
| AuditedContingentRead | Audit binding constructed; LogicException; no unavailable envelope |
| MergeDuplicateAccounts | Audit binding constructed; LogicException; no unavailable envelope |
| SettingsSchoolOnboardingService | Settings binding constructed; LogicException; no unavailable envelope |
| AppendOnlyConsentService | Optional Audit binding constructed; local read factory bypassed |
| PrivacyReviewAuthorizer | BindingResolutionException for unbound PlatformModerationReader |

Constructor counter rose from 0 to 4. No business DB query was needed to
demonstrate the violation. The contract is cheap-detail finding #4 and A2 P1:
pending invocation must fail before dependency construction/effects, including
direct build/new paths. Required direction: defer port resolution until after
the first method admission, or prove each reachable construction path excluded
through source-backed admission. Consent reads must stay active and avoid audit
resolution. Root and author received the concrete challenge; repair verified below.

## Independently reproduced evidence before repair

Pinned helper `scripts/hybrid/artifacts.py::target_php`, image
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`,
actual PHP 8.5.8 / Laravel 13.31.0. Reviewed helper and Compose config verify
network none, read-only checkout, writable bounded task output, no DB service.
Task root: `storage/hybrid/identity-implementation-review/`.

Copied author's exact fixture into task output; copied probe with only
`dirname(__DIR__, 5)` → `dirname(__DIR__, 3)` to retain repository root.
Original probe SHA-256:
`e4bb620d931cfc43de7ebbe05873b125907221334dd8f4a2b11127ff48af3053`.
Original fragment SHA-256:
`0beb79240ad0b5486c8792a96e6be4a3ec87c302947c852cd235d45854716311`.
All source/evidence-index hashes matched at the initial snapshot.

Literal target invocations, from repository root:

```python
from pathlib import Path
import sys
sys.path.insert(0, 'scripts/hybrid')
from artifacts import target_php
out = Path('storage/hybrid/identity-implementation-review').resolve()
for role in ['http', 'console', 'worker', 'scheduler']:
    r = target_php([str(out/'probe.php'), role], out)
    assert r.returncode == 0
r = target_php([str(out/'challenge.php'), 'http'], out)
assert r.returncode == 0  # challenge records exceptions; inspect its JSON
r = target_php([str(out/'extra.php'), 'http'], out)
assert r.returncode == 0
r = target_php([str(out/'lint.php')], out)
assert r.returncode == 0
```

HTTP/worker/scheduler each actually passed **117 assertions / 26 unavailable
cases**; console **178 / 46**. This supersedes earlier planned 116/177 counts.
Real provider and nested Admin/API registrations were traced; all 24 package
commands were tested for role admission; 20 named pending commands ran through
actual Command::run without original command autoload, and actual guard:catalog
ran successfully. Middleware, eight closure event registrations and exact
direct-grant ability correspond to real package origins. Registration is not
full execution proof for each event listener/ability body.

Additional independent checks passed: direct new with supplied fail-fast port
objects for all affected public methods; actual `Container::call` class-method
string (`Class@method`) and instance callback admission; consent
current/currentScoped/isGranted reached the local DB trap while audit construction
remained zero. One initial invalid static-array callback invocation was corrected
to Laravel's supported Class@method form; its failed run is not acceptance proof.
No fake DB results were provided.

The four author mutations independently rejected in the copied fixture:
missing early settings gate → DB trap; stale provider callback → hash rejection;
missing direct method gate → DB trap; wrong reason → exact envelope rejection.
Target lint passed **86 PHP files**. `git diff --check` passed. No DB/feature
tests or broad composer test were run.

## Ownership and preserved behavior

- All 13 move ledger old/new hashes verified against Git HEAD/new files; old
  Identity paths physically absent. Ten files differ only by namespace. Three
  membership files add early admission; school layer also removes admin/gov
  branches. School role rules remain one business source in SchoolOrg. Identity
  PlatformAdminRole stays local; Government classes were not copied.
- IdentityPermissionLayer retains platform-only Admin, local User/admin flag,
  empty school membership condition and merged-account denial. Membership
  unavailability precedes the local query and never becomes an empty list.
  Its school/API/gov grant branches deny. Real context package override is repaired
  during Identity boot. The complete future membership success path was reviewed
  statically, without fake membership/DB fixtures.
- User Authenticatable, credentials, hidden fields/casts, local auth model,
  session/reset models remain. Chatable and three Chatom methods are absent.
- AccountRetentionClock is Identity-owned; reader declares no foreign interface.
  Legacy Platform clock is absent from active binding/classloader in this fixture.
  Cross-service consumers remain B2/B4 work.
- Settings user callback gates membership before User::query; null id/school
  deny early. Consent grant/revoke admission is first, before DB/audit resolution;
  local reads remain active; the build limitation above was subsequently repaired.

## Limits and review provenance

Fixture copies 80 admitted packages / 7075 exact files, with physical foreign
module/Chatom absence and actual negative classloader lookup. It uses manually
selected framework providers, unprojected vendor metadata and direct RuntimeSelection
construction. This is **not** a preflight-validated final closed artifact.
Only cold owner processes ran. Generic serialize/unserialize/failed/network/
dispatch counters are not full instrumentation of framework effects; DB trap,
supplied callback and throwing constructor bindings substantiate the inspected
paths. Common semantic source harness and 15 trees / 112 cold+cached boots remain
pending independently of these positive receipts.

Initial inventory was **72 PHP / 1215 syntactic sites / 142 unresolved**;
final reviewed inventory is **72 / 1373 / 185**, all 1373 classifications
pending; zero-site files are included. The earlier 1207/141 snapshot is
superseded. This owner inventory is not accepted source
coverage. School provider binding/capability attribution, remaining foreign
signatures and old out-of-owner callers remain SchoolOrg/C1 work, explicitly
pending in author report. Common compiler fixes belong to a separate reviewer.

Procedural limitation: despite task's noSwissKnifeMan instruction, reviewer
initially read its installed code-review SKILL.md before reading the full handoff.
No SwissKnifeMan commands were executed; the skill is not used as a source of
review requirements or acceptance. Root was informed and will assign final
acceptance to an additional reviewer without that violation.

### Preserved initial challenge

Task `challenge.php` appends this experiment to the copied real owner probe:

```php
$app->bind(Platform\Contracts\SettingsPort::class, function () use (&$effects): never {
    $effects['constructor']++;
    throw new LogicException('Settings dependency constructed before admission.');
});
foreach ([
    Identity\Application\Authorization\AuditedContingentRead::class,
    Identity\Application\Users\MergeDuplicateAccounts::class,
    Identity\Application\Onboarding\SettingsSchoolOnboardingService::class,
    Identity\Application\Consents\AppendOnlyConsentService::class,
    Identity\Application\Consents\PrivacyReviewAuthorizer::class,
] as $class) {
    $before = $effects;
    try { $value = $app->build($class); $result = ['constructed' => $value::class]; }
    catch (Throwable $e) {
        $result = ['exception' => $e::class, 'message' => $e->getMessage(),
            'envelope' => $e instanceof App\Runtime\CapabilityUnavailable ? $e->envelope() : null];
    }
    $challenge[$class] = ['result' => $result,
        'effects_before' => $before, 'effects_after' => $effects];
}
```

Initial challenge PHP hash
`a06f04ef90f8933fad4ea9ec53ae434bcc552a0f74a97daf2861ebddcde10871`;
JSON receipt hash
`73e84e747ed9f00d8af7f32997e1cfdbdeaca7950491bc5d02fa6340df054ba9`.
Additional 11-check receipt hash
`34c03274ea29325a82260b9c07f6458c3dcc0b897a56993682a5b449a8e282cd`.
Exact initial source hashes and preserved outputs are in ignored
`storage/hybrid/identity-implementation-review/initial-review-hashes.json`;
the source hashes describe the frozen copied fixture, not concurrent author edits.

## Final bounded repair recheck

The author changed all seven affected action constructors to optional
`interface|Closure|null` captures with null defaults, and restored original
consent positional order `authorizer, audit, tenant, history`. Actual Laravel
build uses these defaults without eager port autowiring. Typed getters resolve
injected values/closures or container ports only after the public method's
capability guard. Consent reads resolve the local tenant as required and never
resolve audit. Original business conditions/body order remain after admission.

The frozen initial copied source tree is preserved as
`storage/hybrid/identity-implementation-review/initial-probe-tree/`.
A separate final copied fixture was hash-compared with stable current sources.
The independently repeated **original five build invocations** now all construct
successfully, constructor/effect counters stay zero, and no dependency or
BindingResolutionException occurs. The unchanged original challenge script is
preserved; final-challenge.php changes only output basenames to retain history.
Initial failed receipt remains `initial-challenge-build.json` with the initial
hash above. The author also preserved its exact bytes in plan evidence
`artifacts/A2/identity/independent-major-build-challenge.json`, SHA-256
`73e84e747ed9f00d8af7f32997e1cfdbdeaca7950491bc5d02fa6340df054ba9`.

Expanded author probe was read and then independently run in each process:

| Role | Assertions | Exact unavailable cases |
|---|---:|---:|
| http | 285 | 93 |
| worker | 285 | 93 |
| scheduler | 285 | 93 |
| console | 346 | 113 |

It exercises 14 real build/zero-argument new constructors, every affected
public method via object/Container::call, named and positional lazy injection,
throwing Audit/Settings/Moderation/Membership/Permission constructor bindings,
class@method admission and six active local consent DB boundaries. Witnesses
throw instead of returning invented business data. Zero-admission effect counters
are separate from the six intentional local read boundary counters.

Independent supplementary script repeats eight direct-method/callback admissions
and six consent reads through build/new with a bound throwing AuditPort: **14
checks pass**, local DB boundary reached once per read and audit untouched.
Final four mutations rejected again; target lint 86 / diff check pass again.
Final target AST scan matches author's complete selected 72-file/site ledger
exactly; independently enumerated owner paths and source hashes match. Scanner
hash during this run:
`0c64f27139ff31bc73759400d38deb8cf120ecefde6d0896e21498892df3f681`.
This verifies the pending selected inventory; it does not accept its sites.

Additional literal invocations use the same target helper/output mount:

```python
target_php([str(out/'final-challenge.php'), 'http'], out)
target_php([str(out/'final-extra.php'), 'http'], out)
target_php([str(Path('scripts/hybrid/source-scan.php').resolve()),
    '--input', str(Path('plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/identity/scan-request.json').resolve())], out)
```

```sh
python3 storage/hybrid/identity-implementation-review/negative-probes.py
git diff --check
```

Final supplemental evidence SHA-256:

| Task file | Hash |
|---|---|
| final-challenge.php | `0084e14a652408f6723cfe25ce7b4880a16d0f9ef3c5c209aae17eca0f581e43` |
| final-challenge-build.json | `baefceeb68569cad3df32d497b80eae2cb2c2b614256364978d44960e7211b74` |
| final-extra.php | `549527ad1e4b082ef7df3722c134d851b006ff5aa535220807d10066d1f0bbe3` |
| final-extra-review-checks.json | `86daa0768a884a84ddfdd178762d0fd14ef5d9bc1411f454eecd052d2fc25f89` |
| final-source-scan.json | `a0787415b82fc97deae0701cc863837302a639a60e40cd88ec9f7fae867dd4f1` |
| negative-probes.json | `7c29bd6d67c2ef90f3339843506ad368caeab009d5e5c600806d8973678c3100` |

Full final source/output hash list:
`storage/hybrid/identity-implementation-review/final-review-hashes.json`.
Final author evidence-index SHA-256
`cf03e4d14ef2c8190f35c66a8c5941567ac7198793625c877566c4ff6b9b6ccf`
was independently checked: every indexed source/evidence file hash matches;
no stale/missing entries. Final author report SHA-256
`2a621b97c6bdc7156e8085784e9ba8f09c94edf628c7edbc05394cd27b4ab90a`.
Source closure, full vendor/runtime source inventory, common compiler acceptance,
final closed artifacts and cached matrix remain pending. This bounded report
does not override those gates or the procedural limitation recorded above.
