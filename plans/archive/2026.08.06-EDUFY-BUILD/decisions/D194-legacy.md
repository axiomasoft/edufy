---
id: D194
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Долг, чей якорь указывает на производную проекцию канона, исполняется правкой НОРМАТИВНОГО ИСТОЧНИКА; сами шесть проекций не правит ни один item плана.** Адресация: `Agent_Design.md` → `design/07_AI_AGENTS_REGISTRY` + `08_AI_AGENT_LAYER` + `09_VOICE_LOOP` + `10_AI_DATA_CONTRACT` (+ `domains/DP-06` §0); `Content_Engine.md` → `design/13/14/15`; `Security_Design.md` → `design/04_ACCESS_MODEL`; `BRD (Edufy).md` → `design/05_CAPABILITY_MAP`; `Eval_Design.md` → `design/11_EVAL_SAFETY`; `docs/02_Workflow/MVP и Roadmap.md` → `design/30_roadmap/01_IMPL_ROADMAP`. Приземление: позиция A3 WD-3 (`D168`) правит `05_CAPABILITY_MAP.md`, позиция A3 WI-10 (`D181`) — `11_EVAL_SAFETY.md` §7, позиция 16 класса B (`D171`) — `design/07..10` и `DP-06` §0; `docs/03_Dev/Agent_Design.md` УБРАН из `Files` `P15.1`, правило вынесено в §2 Execution Rules, `Validation` `P0.15` получила машинную проверку «ни один из шести путей не в диффе item'а». **Consequences:** проекции остаются расходящимися с исправленным источником — расхождение растёт на величину правок ревизии (D183 уже измерил 403 и 462 неперенесённые строки) и остаётся долгом docs-слоя после архивации плана; альтернатива (править обе стороны) прямо запрещена P0.1 п.10 и удвоила бы точки рассинхрона. Запись НИЧЕГО не отменяет в D183 — она делает его запрет исполнимым в ТЗ

## Почему

Находка **G3 (Major, confidence med)** аудита дизайна захода 2: три позиции реестров были адресованы проекциям, а нормативный источник не назван ни разу — исполнитель `P15.1` либо нарушил бы D183, либо встал бы на эскалации в ТЕРМИНАЛЬНОЙ фазе плана. RAG:— (repo-grounded: `plan.md` §5 D183; `phases/P0.md` P0.1 Scope Included (10) — список шести проекций и их источников)
