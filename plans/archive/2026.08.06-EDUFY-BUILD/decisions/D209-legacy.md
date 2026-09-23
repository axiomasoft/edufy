---
id: D209
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Публичная поверхность AiCore названа: `AgentRunner` + `AgentRegistry`; направление инверсии — ОТ владельца К AiCore (`P0.9`, F-47/F-51/F-56).** `AiCore\Contracts\AgentRunner` — единственная поверхность вызова доменных tools (`prepare`/`confirm`/`reject`/`run`); `AiCore\Contracts\AgentRegistry::register(AgentDefinition)` — одна точка регистрации агента вместо пяти согласованных правок в четырёх модулях. Каталог tools `08_AI_AGENT_LAYER.md` §4 разведён на «конечный эффект» и «кто пишет»: INSERT в чужую таблицу делает МОДУЛЬ-ВЛАДЕЛЕЦ, который сам и вызвал `AgentRunner`.

## Почему

F-47 при перепроверке подтвердилась ЧАСТИЧНО: цикла в DAG нет (§2 карты уже несёт рёбра `Journal/Moderation/Social → AiCore`), но исполнитель записи нигде не назывался — при первой реализации это дало бы `use Journal\Models\Mark` внутри `AiCore` и красный Deptrac. Инверсия «AiCore зовёт `Contracts` владельца» была бы ребром ВПРАВО и нарушала DAG: `AiCore` стоит ЛЕВЕЕ `Journal`/`Moderation`/`Social`. Поэтому легальны ровно две формы, обе «влево»: владелец зовёт `AgentRunner` и пишет сам, либо AiCore публикует событие `aicore.*` и подписчик исполняет свою судьбу. Вторая половина директивы F-56 (autonomy как ключ `set_`) НЕ исполнена — канон уже несёт явное отрицательное решение (`07_AI_AGENTS_REGISTRY.md` §4, `05_CAPABILITY_MAP.md` §15 п. 6 «Won't-now осознанно»); вердикт — `research/01-audit-triage.md` §4
