---
id: D117
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Состав фазы P10 разбит 5 → 9 items:** схема волны · мессенджер host-side · соцсеть host-side · модерация с FSM-21 · кризис на фактических источниках · витрина с фазами FSM-01 · read-models W9 · инвариантный слой с retention/erasure · драйвер Chatom под внешним гейтом. Обоснование по item'ам — `research/13-p10-communications-moderation-showcase.md` §2

## Почему

Скелет объединял четыре домена (`Messenger`/`Social`/`Moderation`/`Showcase`/`Analytics`) и разнородные риск-классы; при объединении самые дорогие обязательства (кризис на фактических источниках, реализация портов D71/D83, write-фасад D27) становятся невидимыми с доски. Девятый item выделен по правилу `plan-protocol` «тайм-гейтовый Deliverable — отдельный item»: подключение пакета закрыто ВНЕШНИМ гейтом совместимости (D119). Приём тот же, что D92 (P8) и D105 (P9). RAG:— (repo-grounded: `research/13-…` §2)
