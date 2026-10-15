# C4.2 — DEBT-ai B2c-privacy-identity

base: 5a7a83de6f7ce084ac82fa75f6fc15c405b89f73; implementation: 0cb68212c10f29d9d9da50a8ef009bb4716535f6; status: in_progress (item).
paths: apps/identity/bootstrap/catalog/capabilities.json, apps/identity/service.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, architecture/manifests/capabilities.json, contracts/identity/http/v1/operations.json, contracts/identity/http/v1/school-permission-reader.actor-ids-for.response.schema.json, modules/identity/Identity/CONTEXT.md, modules/identity/Identity/routes.php, modules/identity/Identity/src/IdentityServiceProvider.php, modules/identity/Identity/src/Infrastructure/Clients/School/HttpSchoolPermissionReader.php, modules/identity/Identity/src/Infrastructure/Composition/UnavailablePlatformModerationReader.php, modules/identity/Identity/src/Infrastructure/Composition/UnavailableSchoolPermissionReader.php, modules/identity/Identity/src/Presentation/Internal/IdentityReadScope.php, modules/identity/Identity/src/Presentation/Internal/PrivacyReviewHandlers.php, modules/identity/Identity/src/Presentation/Internal/SchoolPermissionHandlers.php, modules/identity/Identity/tests/Feature/PrivacyReviewWireTest.php, plans/2026.10.08-№2-EDUFY-HYBRID/grok/wave-C-proposals.md
ledger: Added ten factual native-authorizer/wire tests and two current Identity-to-School api links; original pending57 and two AI frozen B2 debts remain.

Identity reads current School permissions and serves its native privacy authorizer; absent platform authority remains explicitly unavailable. AI consumer follows.

local: php tools/bin/test identity PrivacyReviewWireTest ->exit0,10passed,27assertions,0skipped. Native authorizer before HTTP; role withdrawal, answered absence versus outage, typed corruption, caller/scope, platform-only and missing provider/configuration tested. Capabilities path enabled one owning identity.privacy_review; generated catalog staged with source manifest.
checks:
- `tools/vendor/bin/pint modules/identity/Identity/routes.php modules/identity/Identity/src/IdentityServiceProvider.php modules/identity/Identity/src/Infrastructure/Clients/School/HttpSchoolPermissionReader.php modules/identity/Identity/src/Infrastructure/Composition/UnavailablePlatformModerationReader.php modules/identity/Identity/src/Infrastructure/Composition/UnavailableSchoolPermissionReader.php modules/identity/Identity/src/Presentation/Internal/IdentityReadScope.php modules/identity/Identity/src/Presentation/Internal/PrivacyReviewHandlers.php modules/identity/Identity/src/Presentation/Internal/SchoolPermissionHandlers.php modules/identity/Identity/tests/Feature/PrivacyReviewWireTest.php`: exit0, 0.32s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/contracts compat --base-dir=storage/hybrid/C4.2/b2c-privacy-identity-base-contracts`: exit0, 0.12s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.18s.
- `bash tools/bin/gate --only=identity --suites`: exit0, 118.7s.
service-suites identity: 6 suites, passed 5, no-tests 1, skeleton 0 (neither counted as passed), failed 0
identity/Identity/application: tests=75, passed=75, failed=0, errors=0, skipped=0, deferred=0
identity/Identity/integration: tests=75, passed=75, failed=0, errors=0, skipped=0, deferred=0
failures: none; all local cases passed on first run. Explicitly named the previously unbound PlatformModerationReader so missing behavior is not hidden as an empty answer or a container binding error.
not_run: Positive platform moderation provider does not exist; no business acceptance claimed. Live transport/provider, OS SIGKILL, closing/full and mirror ci-gate remain unverified/external-blocked as recorded in status.
rollback: revert this unit; keep durable pending work and compatible decoders.
