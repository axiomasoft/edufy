---
id: D161
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**`payload` гос-снапшота получает ЗАКРЫТУЮ json-schema (`additionalProperties: false`); catch-all jsonb в домене `gov_` запрещён.** Запись, не прошедшая схему, отклоняется, а не сохраняется «как есть». **Consequences:** любое расширение состава отчёта требует правки схемы — это цена контроля и одновременно его механизм

## Почему

F-89 `CONFIRMED`. Инв. 82 проверяет allowlist КОЛОНОК и внутрь `payload` не смотрит — catch-all остаётся неконтролируемым каналом для ПДн несовершеннолетнего во внешнюю отчётность. RAG:— (repo-grounded: `research/01-audit-triage.md` строка F-89; `findings/P13-canon-wd3-wd5-recon.md` §A.1)
