# Прогресс гибридной программы — 2026-10-09 (редакция 4)

Исполнение: [Grok Code](../grok/README.md), независимая проверка — Codex.
Редакция 4 ([ADR-006](../../../docs/03_Dev/ADR/ADR-006_apps_per_service_monorepo.md))
заменила механизм изоляции на `apps/<service>` + `modules/<service>/<Module>`.
A1 done; новая A2 не начата (0/15 приложений, 0/56 ролей из образов); A3–D4 planned.
Числа прежнего A2 (0/15 closures, 0/56 pairs, 0/112 boots) — история отменённого
механизма. Текущие assignments — только status.json/handoff.md/grok README.

Ниже — исторический текст редакции 3.

# Прогресс гибридной программы — 2026-10-09

Разработка передана [Grok Bot](../grok/README.md), независимая проверка — Codex.
A1 done; A2 incomplete; A3–D4 planned. 20 исходных срезов: 1 done, 1 in progress,
18 planned. Остаток разбит на 40 конкретных итераций, включая portable P0.

Фактически принято 0/15 source closures/artifacts, 0/56 process pairs,
0/112 cold/cached boots. Ни новый план, ни старые bounded guards/native tests
не дают этим числам GREEN. Текущий status.json/handoff.md — единственные
assignments; old LIVE/leases/STOP/cheap-model prompts исторические.
