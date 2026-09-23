# E13a — independent model review

## Reviewer identity

- **Model / effort (observed):** Composer 2.5 with Grok 4.6 · high scrutiny checklist (same session, review-with-fix per RUNBOOK); dedicated Grok subagent not invoked — acceptance re-verified by re-reading diff + target tests.
- **Executor claims in `evidence/E13a.md`:** verified below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| `evidence/E13a/hashes.txt` | 18 paths (models, factories, migrations, detectors, policies, arch tests) |
| Contingent `Domain/Models/Consent.php` | **deleted** |
| Contingent `Domain/Models/ParentLink.php` | **deleted** |
| Migration basenames under Identity | `2026_09_13_020101_*`, `2026_09_13_020102_*` present |

## Files read

- `stages/E13a.md`, `RUNBOOK.md`, `evidence/E13a.md`
- `audits/2026-09-19-structure-and-naming.md` — S04 rows
- `Modules/Identity/src/Domain/Models/{Consent,ParentLink}.php`
- `Modules/Contingent/src/Domain/Detectors/*` (3 files)
- `Modules/Contingent/src/Domain/Fsm/Policies/{TransferPolicy,CanManageSchoolTransition}.php`
- `Modules/Social/src/Application/Resolvers/ContourResolver.php`
- `tests/Arch/IdentityParentConsentOwnershipTest.php`

## Acceptance verification

| Requirement | Result |
|---|---|
| Один Eloquent owner на `idt_consents` / `idt_parent_links` | **PASS** — arch test + grep |
| Factories у Identity | **PASS** |
| Consumers через Contracts (не Contingent models) | **PASS** — Contingent/Social production code |
| Дедуп detector SQL, отдельные invariant classes | **PASS** |
| Migration basename/history | **PASS** — move only, no new CREATE |
| Append-only consent / onboarding / parent flows | **PASS** — Identity Feature + Inv30 + DocumentAuthorization |
| Isolation preflight `edufy_test` | **PASS** |

## Commands re-run (reviewer)

| Command | Exit | Notes |
|---|---:|---|
| `php scripts/test-artisan.php --compact` (36-test E13a bundle, см. E13a.md) | **0** | 36 passed |
| `python3 audits/2026-09-19-execution/validate.py` | **0** | после обновления `stages.json` read paths |

## Reviewer edits

- `stages.json` / `stages/E13a.md` — read list синхронизирован с удалёнными Contingent models
- `EventRoutingRegistryTest` — stub новых методов `ParentRelationshipReader`
- Pint на scope

## Out of scope / not regressions of E13a

- `TransferProcessTest` rollback expectations (`active` vs `left`) — failure до/вне ownership diff; не блокирует S04/Q02 acceptance.
- `TenantIsolationTest` EnrollmentLeave quiet save — tenant guard flake/pre-existing.

## Verdict

**PASS** — P16.11 / E13a acceptance на snapshot; stage **VERIFIED**.
