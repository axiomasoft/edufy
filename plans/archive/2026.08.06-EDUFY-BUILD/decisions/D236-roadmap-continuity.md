---
id: D236
date: 2026-09-12
status: accepted
item: ''
items: ['P1.2', 'P1.3']
supersedes: ['D191']
superseded_by: null
actor: 'designer/gpt-5.6-sol/high'
---

## Решение

По запросу владельца `$ task:plan-design 2026.08.06-EDUFY-BUILD roadmap` обновить существующую
карту запусков. D191 сохраняется по составу: B3 распущен, P1.2 и P1.3 — solo с прежними
route/Exec/Review; B-GOV/B-MKT сохраняют порядок и верхний route frontier/high с записью
overshoot у implementation-items. Меняется только требование двух сессий для P1.2/P1.3:
это два invocation, контекст выбирает `task.plan_continuity.reduce`, смена route проверяется
до product-журнала. Обычное execution-продолжение — continue-root.

Этот design заканчивается одной рекомендацией:
`exec-items: task:plan-exec 2026.08.06-EDUFY-BUILD P1.2`,
`cold-start-root: design-root-terminal`. Successor в design-сессии не исполняется.
Типизированные continuity/Next и фактический route —
`artifacts/roadmap-continuity-2026-09-12.json`.

## Почему

RAG:—: plan.md §3 (112 routes), journal.jsonl и item-state (17 terminal, 95 not started),
P1/P1.2.md (вход, скаффолд и Validation), D235 (bootstrap), D191 (историческая группировка),
core:plan-protocol §§5–6 (continuity, design-root-terminal, GREEN close и audit admission).
Замена roadmap новым планом дублировала бы контракт. Смена групп/routes не нужна для
актуальной карты; трактовка solo как обязательной холодной сессии противоречит текущему
continuity-контракту. Тексты исторических вердиктов остаются; у D191 изменены только
supersession-метаданные.

## Consequences

roadmap.md, handoff.md, Meta и пояснение P1.3 в plan.md; решение D236,
журнал и их generated views; следующий P1.2 bundle пересобирается из-за изменения plan.md.
Бизнес-спецификации, закрытые результаты P0/P1.1 и scope будущих фаз не меняются.
Start/trigger/release-gates и явное решение владельца для skip сохраняются.
