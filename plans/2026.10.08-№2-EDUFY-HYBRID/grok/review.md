# Проверка реализации Grok — задание Codex

Это инструкция для будущего независимого review, а не факт выполненной
приёмки. Автор Grok готовит code/tests/commit и `iteration.md`; Codex проверяет
результат относительно этого плана, actual requirements и preserved baseline.
Не создавать новые исследовательские фазы/гигабайтные evidence packages.

## Что передаёт Grok

ID итерации/волны, base/head SHA, changed paths, changed contracts/schema,
actual test commands с counts/exits, unrun/blocked checks, profile readiness,
ledger dispositions и rollback. Один актуальный `iteration.md`; компактная
матрица actual результатов. Self-claimed PASS не означает independent acceptance.

## Обязательные точки проверки

| Точка | Что Codex проверяет |
|---|---|
| A2.2 activation | exact controller AST/catalog/startup/schema; no caller activation; subject/cache pre-start replay; literal artifact-only mounts; negative controls. Review pin заполняет reviewer после fixes |
| A2.5 | 15 physical owner closures/artifacts, 56 compositions, 112 actual cold/cached invocations; полный trace; no hidden root vendor/provider fallback; cache swap rejects до execution |
| A5.2 / конец A | actual grants/owner migrations, isolated runner/V3 local FK, zero-discovery negatives, complete edge→contract/slice mapping и blocking impact CI |
| B5.1 / конец B | actual transport fencing/fan-out/replay, Identity current auth/K1, Files K2 same connection/rollback/races, settings/floors/audit/lifecycle, uncertain external delivery |
| C6.2 / конец C | preserved product scenarios каждого owner; pending guards заменены настоящими clients; Government authority, paid AI, mandatory prescreen, actual packages; skeleton/blocker honesty |
| D4.1 / финал | module rehearsals/real chain/fault/load, compatible N/N+1 release/rollback, clean install/full DB restore/reconcile; all profiles/ledger/33 FOUNDATION/7 V corrections |

## Как проверять без циклов

1. Прочитай current status/handoff и только diff/contracts выбранной итерации;
   не исследуй заново unrelated FOUNDATION/audits.
2. Сопоставь acceptance с actual code paths и tests. Возьми representative
   positive/negative для каждого изменённого механизма; physical/files/grants/
   concurrency/boot claims требуют реального результата, static review недостаточно.
3. Не повторяй неизменённый accepted native rebuild/baseline. Повтор нужен при
   изменённых bytes/input/toolchain, конкретном finding или невоспроизводимом claim.
4. Finding содержит path/trigger/expected-vs-actual/impact и requirement.
   Не добавляй новые архитектурные предпочтения или «ещё один аудит» как gate.
5. Grok исправляет findings; Codex rechecks только исправленное и affected
   acceptance. После этого accepted/needs_changes/blocked, с пределом проверки.
6. Result update в существующем `iteration.md`/status/handoff, никаких copied
   source/native indexes/raw scans. Review approval не разрешает product deploy.

Финальный A–D accepted не объявляет Library/Tutoring реализованным продуктом;
blocked production SocKit/mandatory scenario не позволяет complete программу.
Исторический FOUNDATION status остаётся историей, hybrid readiness доказано отдельно.
