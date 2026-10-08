# A2 native primary launch — implementation and actual candidate evidence

2026-10-09. Author `cheap_primary_launch_impl`. **Implementation ready for
independent LA review; actual LA-1/LA-2 values remain independent_review_pending.**
No contextual source classification, owner/source gate, boot, or A2 completion is
accepted by this work.

Edufy cwd/Git root verified as `/home/vostrikov/projects/edufy`. Inputs are the
accepted source `8f5a6e22fe289976da6ed5d589db5a8cce4fa0f8` and immutable positive
input manifests at `b8ad741f41cf9b648ca96dab173e642fa45d553b`: 1960 unique positive
paths. The quarantined learning tree was built from Git objects at b8ad741 and
each staged source was also checked against the accepted source revision. No
live unreviewed Clubs bytes were copied. The resulting tree has 6081 files,
73 locked packages, schema 0, and **0 foreign business files** outside the
profile modules and exact approved contracts.

## Implemented boundary

New `scripts/hybrid/primary-launch.py` provides the native launch controller,
private current-epoch subject/spec/actual objects, fixed immutable candidate
pins, exact configuration checks, pre-start native inspection, source/cache
integrity checks and bounded exact-ID cleanup. Selectors are runtime/role/cache
variant; there is no caller executable, arbitrary argv, startup JSON, proof
executor, expected-SAPI or accepted flag. Object identity is registered in memory;
JSON/nonces/copied objects/foreign factories/earlier epochs cannot authorize a
lookup. The evidence envelope has the v3 exact fields.

`architecture/manifests/launches.json` describes only learning/console/cold with
the actual direct native executable, unchanged artisan primary, complete resolved
environment, owner tree, image, INI/modules, locks/classmap/Composer metadata and
cold cache identity. `scripts/hybrid/launches.schema.json` forbids unexpected keys
in each structural object. Source revision is 8f5a6e22; the real artifact/cache
build revision is b8ad741. The immutable input revision in the launch fingerprint
also binds the whole positive source catalog, not only learning's source list.

These are external release-authority **candidate bytes**. No committed release
revision or independently accepted startup allowlist exists yet.
`LAUNCH_AUTHORITY_REVISION=None` and `REVIEWED_STARTUPS` empty deliberately keep
the accepted path closed. `_derive_launch` rejects pending authority; even a real
candidate ActualLaunch rejects contextual acceptance. Root must independently
review actual values/controller/native trust, then commit and pin the external
authority; an audit pointer or local file does not perform that acceptance.

`source-load-state.php` is a separate diagnostic collector with no product load,
named user declarations or reset. Complete response bytes, precise field/types,
sole included path, guard absence and canonical initial state are checked. The
production primary is artisan itself; the collector and preserved fixed framework
runner never stand in for that primary.

## Actual native startup and primary

The selected image is the exact locally available
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`.
Its inherited ServerSideUp shell entrypoint is inspected and retained as image
metadata. The declared CLI controller explicitly starts `/usr/local/bin/php`
directly; actual Docker Path/Args/Entrypoint prove the shell did not execute.
This is a proposed product console contract, not proof of the existing FPM/NGINX
deployment startup. No `-n`, `-d`, prepend/reset, credential, DB, or shell wrapper
was used to manufacture the selected startup.

An owned unstarted image export inspected 17501 filesystem paths and actual bytes.
There are 0 Modules paths and only empty application directories in the base.
An independent **image-native `/usr/bin/sha256sum`** invocation checked all 32
selected binary/INI/shared-module/startup-script hashes and matched the export.
The actual PHP executable SHA256 is
`d9f11dce4b8933175c5354a80254bd04fb8b5d0878584b8d9b74eab008ab62ba`;
12 shared extension binaries were pinned. Before each real primary start,
the controller re-exported that exact created primary container and compared
native bytes and original path-component types without executing PHP.

Fresh direct native observations report PHP 8.5.8/CLI, selected ordered INI bytes,
empty prepend/append/preload/file-cache/script-encoding/disabled-functions,
CLI OPcache 0 and zend.multibyte Off, 0 user functions/classes/autoloaders and
absent Composer guard. Complete `/usr/bin/env -0` matches Docker Config.Env
after explicitly fixing HOSTNAME and HOME; no credentials were supplied.
PHP Redis reports 6.3.0. These observations alone do not establish absence of
extension-driven execution before main. Exact native module/build provenance and
MINIT/RINIT/hook trust remain an explicit LA-2 dependency, not invented hashes.
`architecture/authority/php-cli-startup-v1.json` records actual values, constraints,
raw evidence hashes and this unresolved issue with status independent_review_pending.

The final real invocation is:

```
/usr/local/bin/php /app/artisan list --raw
```

CWD `/app`; sole source mount is the verified quarantined owner tree, read-only;
rootfs read-only, network none, no published ports, healthcheck disabled, no
capabilities and no-new-privileges. Literal Docker create/start argv, before/after
inspect, native bytes, raw stdout/stderr and cleanup are in the receipts.

Final product exit **255**, stdout empty, expected exception
`Runtime/process does not match the artifact.` at bootstrap/runtime.php:100.
Actual native trace shows `/app/artisan(11): edufy_runtime_preflight()`; CLI's exact
shebang handling accounts for this native line number. Runtime learning and
process console individually match the artifact and allowed_processes. The sole
failing preflight predicate is schema 0 versus required schema 1. This is a
positive prefix execution witness followed by genuine quarantine rejection;
**it is not boot PASS or accepted source availability**.

Offline AST replay of the exact staged artisan/runtime bytes re-derived unchanged
site `fb16c90c2392eba7a6f027f599c2d740111609dcfb2631e3a51705f688f14fb3`,
span [242,265], following the first literal runtime include. It remains pending.
No scanner/symbol/coverage/schema-verifier acceptance path was changed.

Prefix effects include native time/constant initialization, function registration
and preflight reading artifact.json before throwing. Composer/Laravel bootstrap
is later in the immutable primary and was not reached. Source hashes before/after
are identical. No universal instrumentation of arbitrary native I/O is claimed.

## Checks and held common hook

`python3 scripts/hybrid/test-source-load-order.py`: **10/10 PASS**, including the
real bound-role quarantine case, fake/stale/serialized proof, unsupported role/
runtime/cached context, image/executable/argv/prepend/CWD/env/mount/cache/port/
healthcheck mutations, native PHP/INI/extension bytes, symlink components, source/
classmap/cache changes, controller/catalog/audit/schema drift, collector strict
types/complete stdout/unsafe startup state, and pending candidate rejection.

Existing pinned target suites: **13 callbacks, 12 symbols, 13 coverage PASS**.
Staged baseline 4 PASS with framework skipped. Initial staged `--framework` ran
9 cases: 8 PASS, one runner scratch-prefix rejection. The preserved runner requires
`/app/storage/hybrid/source-coverage/`; the initial task scratch was elsewhere.
Root granted the exact temporary
`storage/hybrid/source-coverage/primary-launch-implementation-regression-staged-framework/**`
lease. The unchanged runner's fresh rerun is **9/9 PASS** (65.954 seconds);
the original guard failure is retained. No runner/source-verifier edit was needed.
The first native suite failure (native shebang line 11 versus guessed physical
12) is retained, then corrected and independently rerun. Final tests are clean.

`artifacts.py` remains unchanged, SHA256
`d109365cbe449ff4fe25152e728af1398211a5c725a2d3e0fd28d64bea4b84f1`.
The held common API is a real remaining integration dependency. An exact unapplied
`artifacts.py.proposed.patch` factors all existing integrity checks into a private
helper, preserves verify/closure/promotion behavior, then proposes immutable
current-epoch build subjects with committed source/manifests/package/contract/
composition provenance replay. Its bytes compile; it has **not** been applied or
claimed reviewed/tested. Separate review and root lease precede application.

Fixed internal collector and entrypoint-runner hashes remain exactly v3 pins.
All current source/tool hashes, candidate authority/audit hashes, actual commands,
exits and outputs are in
`artifacts/A2/primary-launch-implementation/implementation-receipt.json`.
No .env, dev DB, global Docker inventory, other project, SKILL.md, source pin
refresh, commit/push, or domain/bootstrap/fixed-runner edit occurred.

New Perplexity research succeeded and is retained verbatim as research evidence.
Official [PHP 8.5.8 CLI source](https://github.com/php/php-src/blob/php-8.5.8/sapi/cli/php_cli.c)
shows request startup before php_execute_script and native shebang handling;
[PHP main source](https://github.com/php/php-src/blob/php-8.5.8/main/main.c) and
[Redis 6.3.0 source](https://github.com/phpredis/phpredis/blob/6.3.0/redis.c) are
source-review entrypoints, not a proven binary build binding.
[Docker create documentation](https://docs.docker.com/reference/cli/docker/container/create/)
confirms explicit entrypoint, network/rootfs and healthcheck controls.
One PHP configuration open timed out and the old internals URL returned 404;
neither is presented as newly read proof. V3's earlier configuration research is
reused honestly. A native linkage shell command was blocked by the automatic
safe-dirs cleanup-text check before execution; no linkage result is claimed.

**Ready next:** separate review of this actual catalog/controller/native evidence;
resolve native trust and committed authority pins and reviewed common hook, then
the already separate contextual source implementation. All-role shared
classification/HTTP/upstream startup remains a separate required contract. This
lane has 0 accepted contextual positives and 0 accepted owner boots.
