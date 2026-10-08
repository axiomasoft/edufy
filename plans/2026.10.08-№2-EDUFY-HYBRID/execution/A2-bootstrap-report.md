# A2.1 bootstrap/cache checkpoint

2026-10-08. Implemented mechanism checkpoint; independent review in
`A2-bootstrap-review.md`. This is not the 112-run owner composition acceptance.
No commits, DB access, network calls or business integration tests were made.

## Implemented boundary

- `bootstrap/runtime.php` validates mandatory external APP_RUNTIME/APP_PROCESS,
  exact artifact owner/process/revision, composition fingerprint and shipping
  file hashes before Composer and any maintenance PHP. No `.env` selector
  fallback. Unknown pairs, conflicting selector values, foreign cache/storage
  overrides, traversal and symlinks fail closed.
- `app/Runtime/CacheIdentity.php` owns config/routes/events/services/packages
  receipts. Each PHP payload is hashed before its path is returned. An initial
  directory is published atomically with its receipt and lock; readers use SH,
  writers/sealing use EX. Generation affects bootstrap caches only; runtime
  storage paths remain stable. Sealed generations are immutable to the writer.
- `RuntimeApplication`, `RuntimeConsoleKernel`, `RuntimeConsoleApplication`,
  `RuntimeRouter`, `ClosedPackageManifest`, `SealedProviderRepository`,
  `LoadRuntimeConfiguration` use the selected compiled manifest. Provider
  registration modes distinguish base/configured/boot/nested. Eager/deferred/
  when metadata is checked against provider records. Global discovery and
  native cache mutation commands are unavailable.
- Routes/middleware match exact provider scope. Deferred booting/booted and
  afterResolving callbacks retain that scope. Known off-role routes remain
  unattached; commands are admitted before reflection/container construction.
  Pending routes/commands use explicit unavailable adapters. Actual provider,
  route and command attempts plus resolved framework registries are traced.
- Config records provide exact `target` keys and ordered `path` overlays.
  Owner empty/null values override neutral defaults. Non-Identity auth uses a
  fail-closed principal guard; no foreign ORM user provider is installed.
- Serialized Laravel queue entrypoints are explicitly unavailable before
  factory/connection/worker/listener/sync payload processing, reason
  `B1_JSON_dispatcher_pending`. The earlier JobProcessing rejection was removed
  because Laravel failure callbacks can deserialize rejected jobs. B1 must add
  versioned JSON delivery; this checkpoint does not certify that legacy engine.
- PHP/Blade view execution is explicitly unavailable at engine resolution,
  before creator/composer/compiler/include effects, reason
  `compiled_view_seal_pending`. View/provider registration is preserved.
  Errors, including unavailable responses, render JSON independently of views.
- `Compile{Config,Route,Event}Cache` use framework compilation helpers with
  their own guarded writers. `composer-runtime-hook.php` handles one operation
  in one generation; `build-runtime-caches.py` runs packages/config/routes/
  events/seal and publishes the complete bundle directory. Its default PHP
  runner is the pinned offline Docker toolchain via `artifacts.target_php`.

Root auth/Chatom and console business configuration was neutralized only after
root confirmed preservation in owning Modules. `routes/health.php` supplies
the explicit health route. Legacy root web template source remains unselected.

## Verification evidence

Actual toolchain: existing local image
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`,
PHP **8.5.8**, installed Laravel **13.31.0**. Host PHP 8.4.1 was not used to
claim target compatibility. Compose used `network_mode:none`, read-only repo,
one bounded task output overlay, no DB/ports/persistent volumes.

Command:

```sh
EDUFY_A2_UID=1000 EDUFY_A2_GID=1000 \
EDUFY_A2_OUTPUT=/home/vostrikov/projects/edufy/storage/hybrid/a2-bootstrap-tooling \
docker compose -p edufy_hybrid_a2_bootstrap \
  -f docker/compose.hybrid-tooling.yaml \
  -f storage/hybrid/a2-bootstrap-tooling/override.json \
  up --abort-on-container-exit --exit-code-from tooling
```

The task override runs `tests/Architecture/Runtime/Bootstrap/run.php`.
Latest completed run: exit 0, all four fixtures passed:

| Fixture | Evidence |
|---|---|
| preflight.php | 149 assertions; all 56 selector pairs; five cache tamper sentinels; entrypoint rejection before Composer/maintenance; no database loaded |
| framework.php | 51 assertions on actual Laravel; real provider binding, off-role/pending/unknown registration, provider provenance and deferred callback, queue and existing PHP/Blade sentinels, JSON 503 |
| cache-bundle.php | real seven-provider fixture, five sealed cache files, cached route roundtrip, five actual session/cache/filesystem/logging/storage paths equal cold/cached |
| concurrency.php | four concurrent cold writers, 200 write+verify iterations, complete coherent receipt |

Target `php -l`: **53 files passed** across owned runtime/bootstrap/config/
routes/tests/entrypoints. Python compile and scoped `git diff --check` passed.
Kernel lane separately confirmed target PHP 8.5.8 / 134 assertions after the
empty RegistrationScope guard; its receipt belongs to that lane.

## Remaining integration and handoff

1. Owner provider rewrites and exact fragments must supply their real local
   registrations, callbacks and named pending operation admission. Fixtures
   above deliberately do not claim physical owner artifact closure.
2. Real 56 cold + 56 cached boots, positive registrations and negative foreign
   classes/packages, belong to integrated A2 verification after artifact closure.
3. Cache compilation and serving must use the same absolute artifact base path.
   Generation paths are fixed; relocatable cached framework config is not
   claimed. D3 must enforce final image mount/base-path agreement.
4. Activation coverage and source-edge acceptance remain pending in the compiler.
   Queue JSON protocols, principal verification and compiled view admission are
   named unavailable operations, not production fakes or successful stubs.
5. Concurrent and view fixtures retain small output trees under
   `storage/hybrid/a2-bootstrap-tooling/`. A command hook rejected creation of
   a test containing dynamic rmdir cleanup; the safer test retains its bounded
   outputs. Existing fixture cleanups otherwise remain scoped to their own roots.

No owner files, shared Composer manifest, package source, kernel implementation
or common artifact manifests were changed by this lane.
