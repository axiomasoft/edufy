---
id: D229
date: 2026-09-19
status: accepted
item: 'P0.15'
items: ['P0.15', 'P0.14', 'P10', 'P10.9']
supersedes: []
superseded_by: null
---
## Решение

**`OQ-26` — ЗАКРЫТ: донор расширил верхнюю границу констрейнта `illuminate/*` до `^13.0`.**

Contribution выполнен в репозитории донора (`~/projects/packages/chatom`), commit
`2c453552eee95b1d01cf5a3f509f4e13cc68f02f` (2026-09-19, `feat(core): расширить поддержку
Laravel 13 в констрейнтах illuminate`). Edufy подключил `axioma-studio/chatom` через path-репозиторий
(`/opt/chatom/packages/core`); item **P10.9 GREEN** (`edufy` `69e8ef5`).

**Что закрыто:** внешний гейт совместимости Chatom ↔ Laravel 13 (D119); старт и закрытие P10.9;
релизный гейт мессенджера снимается конфигом `MESSENGER_DRIVER=chatom` при `release_gate_lifted`.

**Остаточный риск:** git-тегов у донора нет — pin по commit SHA, не по immutable release.

## Почему

Находка **1** аудита `## Audit P0 — 2026-08-13 (заход №2)`: `roadmap.md`:67/296 числят
вердикт по `OQ-26` за `P0.14`, хотя её Scope Included называет только `OQ-8`, а собственный
артефакт `P0.14` (`artifacts/p2-migration-inventory.md`:1376–1382) это опровергает дословно —
`OQ-26` «не тронут». Носителя вопрос не имел, хотя `P10.9` объявляет себя неисполнимым до
вердикта по нему.

Вердикт владельца/донора получен исполнением contribution (P0.14) и проверкой на живом checkout
2026-09-19; форк констрейнта Edufy (вариант B, D119) не применялся.

RAG:— (repo-grounded: `decisions/legacy-discussion.md` развилка 30 `Resolved → D119`;
`phases/P10/P10.9.md`:40,57; `artifacts/P10.9-execution/verification.md`).
