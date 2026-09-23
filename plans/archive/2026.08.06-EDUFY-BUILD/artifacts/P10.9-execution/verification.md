# P10.9 verification

**Date:** 2026-09-19  
**Item:** P10.9 — Chatom driver, `school_messenger` panel, host pipes, release gate lift  
**Outcome:** 🟢 **GREEN**

## External gate (OQ-26) — cleared

| Check | Evidence | Result |
|:--|:--|:--|
| Donor contribution | `~/projects/packages/chatom` commit `2c453552eee95b1d01cf5a3f509f4e13cc68f02f` — `illuminate/*: ^11.0\|^12.0\|^13.0` | ✅ |
| OQ-26 / D229 | `decisions/D229-oq26-chatom-laravel13-constraint.md` → `accepted` (donor extended upper bound) | ✅ |
| Edufy package pin | `composer.json` path `/opt/chatom/packages/core`; `composer.lock` `axioma-studio/chatom` dev-main | ✅ |
| Edufy product commit | `69e8ef5` — `ChatomMessengerDriver`, panel, pipes, middleware | ✅ |

## Deliverables

| Area | Status |
|:--|:--|
| `axioma-studio/chatom` wired (path repo, no constraint bypass) | ✅ |
| Panel `school_messenger` (uuid7, `direct`/`edufy_group`/`edufy_announcement`) | ✅ |
| 16-stage pipeline + `PrescreenGatePipe` / `RecordModerationPipe` | ✅ |
| `ChatomMessengerDriver` behind `MessengerPort` / `MessengerGate` only | ✅ |
| `BlockPackageRoutes` → 403 on `chatom.channels.store` / `chatom.channels.members.store` | ✅ |
| `release_gate_lifted` when `MESSENGER_DRIVER=chatom` | ✅ |
| Pipeline composition contract test | ✅ |
| `direct()` idempotent; announcement member cannot send; `hard_block` holding | ✅ |

## Tests

```text
php artisan test --filter=Chatom
→ 9 passed (17 assertions)

php artisan test --filter=Messenger
→ 68 passed (112 assertions)
```

## Carry-forward

```text
bash scripts/check-carry-forward.sh → GREEN
```
