# P4.7 independent integration — D29

Base: `0af32b810d0d7d2fce5734585fd94e7dac753ab1`, categories from `c8cc7f1e`.
Scoped source diff is in this commit. Planner and CLAUDE.md were not edited.

Implemented: Notifications image staging of every producer's category JSON, retaining
Platform staging; catalog/tool changes now mark image provenance dirty. W11 validates
notification schema, directory/producer/module ownership, cross-file duplicates,
missing legacy producer catalogs and the mandatory moderation floor. Existing
release-catalogs Notifications support is documented and tested without running a release.
Category values were preserved; no remote operation, registrar, manifest or runtime
admission/routing binding was removed or activated.

## Checked

- `php tools/tests/workspace-schema.php`: exit 0, 112 controls (includes real repository catalogs).
- `php tools/tests/image-catalogs.php`: exit 0, 6 controls; exact staged bytes/file set for
  Notifications and Platform, no foreign code/unrelated contracts; missing data refused.
- `bash tools/tests/catalog-release.sh`: exit 0, 8 controls with **fake Docker**:
  immutable reference, owner label, required DB config, both owner commands,
  no source/env mounts or credentials in argv, no enforcement activation, real exit propagation.
  This is not an image/release smoke.
- `php tools/tests/notification-catalog-parity.php`: exit 0; every field, owner, channel,
  floor and actual DTO default from 11 legacy registrars matches 19 declarations,
  plus the native moderation floor = 20. Clubs' unavailable registration admission
  is replaced only inside this declaration collector; no runtime capability claim.
- Suite run `s183809333279`: 2 cases passed / 17 assertions (sync/no-op with timestamps
  and no SQL writes; school/crisis admission and idempotent replay); 1 fixture error,
  not a green run. A method-only selector did not match the owner-boundary class,
  so OwnerRuntimeFixture refused before the delivery test body.
- Corrected scoped delivery run `s183915335069`: exit 0, 1 case / 8 assertions;
  real catalog sync retains `aicore` ownership and school/crisis still delivers
  with disabled preferences and daily digest. Prepared guard/catalog bindings
  deliberately throw if runtime admission/delivery tries to use them.
  Selector: `ExternalIntentTest(?:::test_mandatory_crisis_delivers_immediately_with_disabled_preferences_and_daily_digest_policy)?$`.
  Both runs used `tools/bin/suite notifications Notifications integration --filter=...`,
  shared heavy lock, unique owned `_test` DBs, COMPOSE_DISABLE_ENV_FILE=1, UID/GID=0;
  pgsql healthy before execution, migrations/fixtures through the guarded runner,
  resources cleaned by suite. Summaries: `storage/hybrid/suite/<run_id>.json`.
- Scoped PHP/shell syntax and `git diff --check`: exit 0.

## Pending / explicit ownership mismatch

The plan requires producer ownership, but the working legacy caller is
`school -> notifications.intents.submit(category=crisis)` while `crisis` belongs
to `ai/AiCore`. Compatibility is preserved and delivery/replay are covered;
the prepared guard would deny this caller. No silent ownership transfer or
allowlist exception was introduced. Agree the producer/category route and
existing-projection/replay migration before enabling enforcement or retiring
category_registry/module_catalog and their ports/registrars.

P4.6 dependency/planner acceptance is coordinated separately. Independent review,
isolated-image smoke, real release, full gate and final P7.3 readiness remain pending.
No full/gate/snapshot/subagents/push or production execution.
