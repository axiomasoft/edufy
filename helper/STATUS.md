# STATUS — PLAN2 (2026.10.19-№1-TARGET-ARCH), обновлено 2026-10-22

**Где остановились:** P4.2 закрыт кодом — коммит `aa1b17d5` «consolidate club membership and public owner APIs
(PLAN2.P4.2)». **Следующий — P4.3** (identity): в плане `status: todo`, все 10 юнитов `todo`; в коде новых
операций нет — `contracts/identity/http/v1/operations.json` содержит 35 старых операций, ни одной из
`identity.principal.resolve|guardianship.read|consent.*|global_grants.*`.

## Готово
- P1 фундамент, P2 инструменты, P3 слияние cells (Clubs→school `16e624b7`, review P3.3 `cc98d09d`)
- P4.1 school owner API `539c1f56`; P4.2 club membership/public owner APIs `aa1b17d5`

## Впереди
P4.3 identity → P4.4 review P4.1–P4.3 (read-only) → P4.5 settings snapshot → P4.6–P4.12 → P5 контуры → P6 → P7.

## Источники (academici/swissknifeman-axioma-workspace, main)
- `projects/edufy/plans/ACTIVE.md` — активный план = TARGET-ARCH
- `projects/edufy/plans/2026.10.19-№1-TARGET-ARCH/plan.json` (правила, цель)
- `.../phases/P4/P4.3.json` + `.../phases/P4/P4.3/U1..U10.json` (юниты)
- `.../phases/P4/P4.4.json`, `.../phases/P4/P4.5.json`
- `.../knowledge/remote-api-catalog.json` (#identity → копия `helper/catalog-identity.md`),
  `.../knowledge/execution-model.json` (рецепты), `.../log.jsonl` (лог исполнения)
- Критерий: `tools/tests/target-architecture.json` секция `identity` (ops_present / handler_bound /
  producer_test / ops_absent — 30 удаляемых).

## Последнее
- 2026-10-22: создан `helper/` (стратегия, статус, итерации). Код P4.3 ещё не начат.
- 2026-10-22: 0.1 инвентаризация готова → следующий 1.1 контракты.
- 2026-10-22: 1.1 контракты (7 draft ops) → следующий 1.2 principal.resolve.
- 2026-10-22: 1.2 principal.resolve (код, без регистрации — 1.7) → следующий 1.3 guardianship.read.
- 2026-10-22: 1.3 guardianship.read (код) → следующий 1.4 consent.read.
- 2026-10-22: 1.4 consent.read (код) → следующий 1.5 consent.grant/revoke.
- 2026-10-22: 1.5 consent.grant/revoke (код) → следующий 1.6 global_grants.
- 2026-10-22: 1.6 global_grants (код) → следующий 1.7 регистрация.
- 2026-10-22: 1.7 регистрация → следующий 1.8 WireTests.
- 2026-10-22: 1.8 WireTests principal/guardianship (написаны) → следующий 1.9.
- 2026-10-22: 1.9 WireTests consent/grants (написаны). U1 код готов → следующий T1 (нужен docker), параллельно можно 2.1.
- 2026-10-22: D-11 → ревью P4.4; 2.1 Marketplace principal-адаптеры → следующий 2.2.
- 2026-10-22: 2.2 Marketplace consent/guardianship/grants → следующий 3.1 Government.
- 2026-10-22: 1.10 durable idempotency identity → далее port_move guard, 3.1.
- 2026-10-22: guard port_move (post-condition + selftest).
- 2026-10-22: 3.1 Government account reader → следующий 3.2.
- 2026-10-22: 3.2 Government ministry (локально, удалён Unavailable) → следующий 4.1 Notifications.
- 2026-10-22: PROPOSALS.md (P-1); 4.1 Notifications → следующий 5.1.
