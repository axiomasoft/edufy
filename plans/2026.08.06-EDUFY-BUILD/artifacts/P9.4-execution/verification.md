# P9.4 execution verification

**Item:** P9.4 — Grants, entitlement, plan-change, `EntitlementPort`  
**Date:** 2026-09-18  
**Mechanism:** Monthly reset per account in one transaction: lock → optional `expiry` (−min(grant_remainder, balance)) before `plan_grant` (+`bil_entitlements.value`, `period_key=YYYY-MM`); idempotency via partial unique on `plan_grant`; `EntitlementPort` reads `bil_entitlements`; detector for accounts without `ai_credits`; gate on `billing.purchased_expiry_months > 0`.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="--testsuite=Feature --filter=BillingGrants"` | 9 passed |
| `make test ARGS="tests/Feature/Billing/Ledger"` | 9 passed |
| `make test ARGS="tests/Feature/AiCore/Registry/AgentRegistryTest.php --filter=entitlement"` | 1 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables

| # | Artifact | Notes |
|:--|:--|:--|
| 1 | `Application/Grants/{ResetGrants,ApplyPlanChangeGrant,ComputeGrantRemainder}` | Canon order expiry→grant; remainder from ledger consumes |
| 2 | `Application/Entitlements/{AssignEntitlement,ResolveEntitlement}` + `EntitlementRepository` | Real `EntitlementPort`; P8 fallback audit preserved |
| 3 | `billing:grants:reset` + `billing:entitlements:assign` | Monthly schedule; admin assign with audit |
| 4 | `GrantApplied` / `GrantExpired` + `events-registry.json` | Outbox events |
| 5 | `AppendEntry` chain-only retry | Plan-grant idempotency surfaces `UniqueConstraintViolationException` |
| 6 | `tests/Feature/Billing/Grants/**` | 7 canon cases + inv-50 arch grep |

## Known deviations

| Topic | Note |
|:--|:--|
| School-level `billing.grant_rollover` writes | Platform SettingsPort requires platform actor policy for billing category; rollover=full branch covered via SettingsPort test double |
| `DefaultEntitlementResolver` (AiCore) | Binding removed; Billing `ResolveEntitlement` is SSOT |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P9.5
