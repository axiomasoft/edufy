# LEGACY — retired by ADR-006 (P0 marker)

This directory belongs to the retired single-root hybrid mechanism (APP_RUNTIME,
source-closure compiler, launch controller, native authority, receipts).
It is kept read-only until A2.5 deletes it. Do not extend it, do not assign new
tasks to it, do not use it as a check for the new apps-per-service layout, and do
not repair `scripts/hybrid/test-*` failures caused by the cleanup.

See docs/03_Dev/ADR/ADR-006_apps_per_service_monorepo.md and
plans/2026.10.08-№2-EDUFY-HYBRID/grok/README.md §2.7.
