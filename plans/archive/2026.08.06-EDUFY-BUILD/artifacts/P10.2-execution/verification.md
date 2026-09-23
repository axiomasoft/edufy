# P10.2 execution verification

**Item:** P10.2 — Messenger host-side safety layer (`MessengerGate`, deny-by-default policies, holding queue, bridge-inbox)  
**Date:** 2026-09-18  
**Mechanism:** `MessengerPort` + fake driver + config deny; `MessengerGate` as sole path; `ConnectionPolicyResolver` / `AgeGate`; platform seed; `HoldingQueue` / `ReleaseHeldMessage`; `BridgeInbox`; domain events + registry; Feature tests.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="--testsuite=Feature --filter=Messenger"` | **56 passed** (91 assertions), 0 failed |
| `docker compose exec app php scripts/test-artisan.php --testsuite=Feature --filter=Messenger` | **56 passed** (91 assertions) |
| `bash scripts/check-carry-forward.sh` | GREEN |
| `vendor/bin/pint Modules/Messenger tests/Feature/Messenger` | OK |

## Validation checklist (P10.2 spec)

| # | Requirement | Covered by |
|:--|:--|:--|
| 1 | ≥12 role pairs without policy row → `policy_missing` | `MessengerGateTest` |
| 2 | Removing any platform seed row keeps access closed | `DenyByDefaultTest` (parametrized over seed matrix) |
| 3 | `club_leader → student` forbidden without vetting, allowed with | `MessengerGateTest` |
| 4 | Adult ↔ stranger child DM forbidden under any school config | `MessengerGateTest` |
| 5 | `min_target_age` evaluated on target | `MessengerGateTest` |
| 6 | Parent add without confirmed link → deny | `MessengerGateTest` |
| 7 | `hard_block`: no driver call, one held+report pair | `HoldingQueueTest` |
| 8 | Duplicate bridge `event_id` → idempotent | `BridgeInboxTest` |
| 9 | No direct `MessengerPort` usage outside gate layer | `DenyByDefaultTest` grep detector |

## Deliverables

| Layer | Files |
|:--|:--|
| Contract | `MessengerPort`, `GateDecision`, `GateDenyCode`, channel/message/history refs |
| Gate | `MessengerGate`, `GateConnectionContext`, `MessengerGateException` |
| Policies | `ConnectionPolicyResolver`, `AgeGate`, `PlatformPolicyCatalog`, `StoreSchoolMessagePolicy` |
| Holding | `HoldingQueue`, `ReleaseHeldMessage`, store repositories |
| Bridge | `BridgeInbox` |
| Infrastructure | `FakeMessengerDriver`, `MessengerDriverManager`, `MessengerServiceBindings` |
| Config / seed | `config/messenger.php`, `MessengerPolicySeeder` |
| Events | `ChannelCreated`, `MemberAdded`, `MessageSent`, `GateDenied`, `MessengerEvents`, `events-registry.json` |
| Tests | 4 Feature files + `support.php` |

## Architectural notes

- `MessengerGate` is the only path to driver operations; bindings live in `Infrastructure/MessengerServiceBindings.php` (grep-safe).
- Platform policy resolution uses `TenantContext::runPlatform()`; `MessagePolicy::allowsPlatformSchoolRows()` set to `false` to avoid ambiguous tenant SQL on platform reads.
- `club_leader → student`: seed row is `forbidden`; gate elevates to `own_club_only` only when `ClubLeadership::canLead()` is true.
- Prod driver empty → `LogicException` (mirrors AiCore `LlmDriverManager`); tests use `MESSENGER_DRIVER=fake`.

## Test hygiene fix

- Scoped-instance pollution in `club_leader` test fixed via `forgetInstance(MessengerGate::class)` when rebinding mocks.
- Removed redundant `Mockery::close()` from `support.php` (Pest handles teardown; double-close triggered PHPUnit warning under `failOnWarning`).

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P10.3
