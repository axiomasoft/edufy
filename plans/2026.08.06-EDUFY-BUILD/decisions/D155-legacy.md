---
id: D155
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Ступень `region` регистрируется ОДНОЙ строкой реестра ступеней + морф-целью `kb_entries.scope → org_regions`; код `KbResolver` не меняется** (закрытие долга D132). Доказательство — машинное: тест резолюции `region → school → class` зелёный ПРИ пустом `git diff` по путям `KbResolver`. **Consequences:** заголовочная формулировка волны W10 «наследование регион → школа → класс» становится исполненной и данными, а не только механизмом; любой дифф в резолвере в этом item'е = дефект, а не работа

## Почему

P11.2 построила резолвер level-agnostic именно ради этого; правка резолвера означала бы, что level-agnostic-свойство не было достигнуто. RAG:— (repo-grounded: `plan.md` §5 D132; `phases/P11.md`:131; `research/16-p13-government-marketplace.md` §4.3)
