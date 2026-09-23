# P8.2 verification

## Test runs

| Command | Result |
|---|---|
| `make test-preflight` | GREEN |
| `php scripts/test-artisan.php tests/Feature/AiCore/Registry/AgentRegistryTest.php` | 7 passed (10 assertions) |
| `php scripts/test-artisan.php tests/Arch/AgentRegistryCoverageTest.php` | 3 passed (11 assertions) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Acceptance (P8.2 validation)

| # | Criterion | Evidence |
|---|---|---|
| 1 | 8 definitions registered; `AgentRegistry::all()` returns 8 | `registers eight canonical agents at bootstrap` |
| 2 | Idempotent seed → 8 `ai_agents` rows, no drift on second run | `seeds ai_agents idempotently from the registry` |
| 3 | Arch test registry ↔ DB bidirectional | `keeps ai_agents rows aligned with the in-memory agent registry` |
| 4 | Hard-floor weakening rejected by resolver | `rejects weakening a hard-floor agent autonomy at school scope` |
| 5 | Configurable agent tightening applied | `allows tightening a configurable agent autonomy at school scope` |
| 6 | `EntitlementPort` default + audit when unchecked | `answers entitlement through default_enabled and is_active with an audit record` |
| 7 | No direct `ai_agents.autonomy` reads in domain code | `forbids direct reads of ai_agents.autonomy outside persistence layers` |
| 8 | Each definition has registered api capability slug | `requires every registered agent definition to expose a configured api capability slug` |
| 9 | Missing capability slug rejected at register | `rejects agent registration when capability slug is missing from api catalog` |

## Known deviations

| Spec / canon | Executed |
|---|---|
| D97 vs canon §4 negative verdict on school-level autonomy | Autonomy moved to `ai.agent_autonomy.<code>` with `platform_minimum`; hard-floor enforced by resolver — debt P0.15 |
| Nine §4 capability slugs only | Added `api.tutor.hint` (10th) — tutor agent outside §4 tools catalog |
| `credit_price` assignment | Left at schema default `0` — no tariff grid until P9 |

## Deliverables

- `AgentDefinition` / `AgentRegistry` contracts + 8 canon definitions
- `ResolveEffectiveAutonomy` + 8 `ai.agent_autonomy.*` settings keys
- `AiAgentsSeeder` (idempotent from registry)
- `Billing\Contracts\EntitlementPort` + `DefaultEntitlementResolver`
- `config/az-guard.php` `api_capabilities` + `ApiCapabilityCatalogBuilder`
- `tests/Arch/AgentRegistryCoverageTest.php` + `tests/Feature/AiCore/Registry/AgentRegistryTest.php`
