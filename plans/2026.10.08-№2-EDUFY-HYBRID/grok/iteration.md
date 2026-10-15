# C4.2 — DEBT-ai B2c-privacy-ai

base: 149b525b0e3b24603d155325a4f412c1f74f82d3; implementation: 81c13a6487cae1162677e6bef714816be1d59988; status: in_progress (item).
paths: architecture/ledger/closed-iteration-debt.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/AiCoreServiceProvider.php, modules/ai/AiCore/src/Application/Ports/Identity/PrivacyReviewAuthority.php, modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpPrivacyReviewAuthority.php, modules/ai/AiCore/src/Infrastructure/Unavailable/IdentityPrivacyReviewAuthority.php, modules/ai/AiCore/tests/Feature/Run/PrivacyAuthorityClientTest.php
ledger: Retired privacy frozen debt, current by_operation and five api links updated to C4.2. New test row has10actual passes; existing pending:C4.2 stays57.

AI privacy authority reads Identity over HTTP and distinguishes refusal from unavailability. Crisis is the last frozen B2 debt.

local: php tools/bin/test ai PrivacyAuthorityClientTest ->exit0,10passed,13assertions,0skipped,37deferred. Existing owner double covers actual HTTP, fresh reads, malformed/empty role, denied service credentials, invalid actor/scope and provider binding.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/AiCoreServiceProvider.php modules/ai/AiCore/src/Application/Ports/Identity/PrivacyReviewAuthority.php modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpPrivacyReviewAuthority.php modules/ai/AiCore/src/Infrastructure/Unavailable/IdentityPrivacyReviewAuthority.php modules/ai/AiCore/tests/Feature/Run/PrivacyAuthorityClientTest.php`: exit0, 0.42s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.14s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 40.21s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=145, passed=145, failed=0, errors=0, skipped=0, deferred=37
ai/AiCore/integration: tests=145, passed=145, failed=0, errors=0, skipped=0, deferred=37
failures: none; ten local cases passed on first run.
not_run: Real owner transport, positive platform moderation provider (absent), LLM/Commerce sandbox (absent per owner), OS SIGKILL, closing/full and mirror ci-gate (billing blocked). No live/business acceptance from doubles.
rollback: revert this unit; keep durable pending work and compatible decoders.
