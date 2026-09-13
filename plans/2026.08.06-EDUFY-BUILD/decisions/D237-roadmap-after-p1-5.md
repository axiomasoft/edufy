---
id: D237
date: 2026-09-13
status: accepted
item: ''
items: ['P1.6', 'P2.1']
supersedes: []
superseded_by: null
actor: 'designer/gpt-5.6-sol/high'
---

## Решение

По запросу владельца `$ task:plan-design 2026.08.06-EDUFY-BUILD roadmap` сверить карту
с текущим журналом после P1.5. Завершён 21 из 112 items: 7 🟢 и 14 🟠; осталось 91,
из них 2 plan-exec (P1.6/P2.1), 89 manual. Следующий готовый item — P1.6,
implementation/medium, plan-exec, solo. P2.1 ждёт закрытия P1 после P1.6 и фазовых gates.
CI исключён из P1.3 явным решением владельца; это отклонение сохраняется и не
переадресуется в P1.6. Существующие partial seed/bootstrap использовать как вход,
полноту доказывать Validation P1.6. Groups, Routing/Review, спецификации items и
исторические результаты не меняются. D236 остаётся историческим решением continuity.

Этот design заканчивается ровно одним Next:
`exec-items: task:plan-exec 2026.08.06-EDUFY-BUILD P1.6`,
`cold-start-root: design-root-terminal`. Successor здесь не исполняется.

## Почему

RAG:—: plan.md §3 Routing; journal.jsonl и сгенерированные item-state P1.1–P1.6;
phases/P1/P1.6.md; artifacts/P1.5-validation/report.md; terminal-evidence P1.3
(решение владельца о CI); D235/D236 и core:plan-protocol §§4–6. Прежний roadmap
обещал уже исполненные P1.2–P1.5 и неверно считал оставшиеся маршруты.
Внешних предпосылок это обновление не меняет.

## Consequences

Обновляются roadmap.md, handoff.md, авторский provenance plan.md; добавляются этот D#,
design-события журнала и их generated views. Bundle только следующего P1.6
пересобирается из актуальных входов; будущее producer-зависимое P2.1 не объявляется готовым.
Continuity и delivery: artifacts/roadmap-continuity-2026-09-13.json и
artifacts/roadmap-delivery-2026-09-13.json. Product-items, release/owner-gates,
CI и чужие исходные правки не исполняются/не принимаются этим design.
