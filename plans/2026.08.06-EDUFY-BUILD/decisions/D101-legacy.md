---
id: D101
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Person-level AI-носители: профиль обучения кладёт фаза, полнота держится атрибутом.** `idt_knowledge_map` создаётся в целевой редакции §1 канона в `Modules/AiCore` (D30 адресовал person-level AI-носители фазе P8, F-54 слил контур); **колонок привязки к материалам НЕ создаётся** — доменов `edu_`/`lib_`/`kb_`/`crs_` до P11 нет (приём D41/D25), адресат P11/P0.15. Пять носителей контура (`idt_knowledge_map`, `ai_recommendations`, `ai_lesson_summaries`, `ai_crisis_events`, `ai_task_payloads`) несут `#[PersonalData]` и обязаны иметь зарегистрированные обработчики retention И erasure (D53) — иначе arch-тест полноты P5.4 красный; линтер периметра инв. 80 строится **по списку моделей**, а не по префиксу таблицы. **Consequences:** приоритет владельца «профили обучения на разных материалах» исполнен наполовину — носитель есть, привязка к материалам приходит P11; ограничение названо явно и уходит во вход P0.15; гейт: карта модулей после P0.9/P0.10 не назвала владельца — эскалация (приём D34/D75), самостоятельный выбор запрещён

## Почему

F-92 `CONFIRMED`, дословный сценарий: «родитель отзывает consent `ai_behavior_analysis` и подаёт erasure — карта знаний и AI-профиль продолжают жить на person-уровне и питают AI-выдачу школы B». F-90 `CONFIRMED` показывает, что префиксный линтер периметра не видит `idt_knowledge_map` (префикс `idt_`). RAG:— (repo-grounded: `findings/canon-revision-audit.md` F-90/F-92; `findings/P8-canon-w7-ai-core-recon.md` §A.6/§E; `brief/01-refinements.md` 2026-08-06; `plan.md` §5 D30/D53)
