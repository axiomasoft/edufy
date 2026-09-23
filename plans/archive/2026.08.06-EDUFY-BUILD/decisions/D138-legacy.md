---
id: D138
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Гейт предобучения (уровень 1 педмодели) кладётся портом с дефолтом `false`; его ВЫЗОВ в потоке сдачи ДЗ — встречное обязательство, а не работа W10.** Фаза сдаёт `ContentStudio\Contracts\PretrainingGate::isSatisfied(studentId, topicId)`, идемпотентный Action фиксации прохождения и ключ `kb.pretraining_gate_enabled` (`scope_levels=["school"]`, дефолт `false` — §9.4 канона дословно). **Consequences:** пока вызов не встроен, включение ключа школой не даёт эффекта — ограничение названо явно в Completion Notes P11.5 и в `handoff.Remaining`, адресат P0.15 (он же назначает волну `lsn_`/`crs_`); при дефолте `false` поведение потока сдачи не меняется, поэтому отсрочка безопасна. Альтернатива (встроить вызов самим) означала бы правку FSM сдачи ДЗ чужой фазой-владельцем (Journal, P4.5 уже детализирована без гейта) — запрещённый класс

## Почему

Док 13 §5 говорит, что гейт проверяет «`lsn_assignments`/`jrn_submissions`-flow (as-is) МОЖЕТ проверять» — то есть потребление конфигурируемо и принадлежит владельцу потока; `lsn_assignments` создаёт P4 в минимальной редакции (D41), а её FSM сдачи (P4.5) детализирована без этого гейта. RAG:— (repo-grounded: `plans/EDUFY-2/root/10_design/13_KNOWLEDGE_BASE.md` §5; `plan.md` §5 D41; `phases/P4.md` item P4.5; `research/14-p11-knowledge-base.md` §4.8)
