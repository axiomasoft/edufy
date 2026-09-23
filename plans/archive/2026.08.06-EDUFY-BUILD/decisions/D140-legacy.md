---
id: D140
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Retention и erasure контура `kb_` регистрируются в реестре сквозных операций, а периметр изоляции инв. 80 расширяется на `kb_pretraining_completions` списком моделей.** `kb_pretraining_completions` несёт `#[PersonalData(subject: student)]` и удаляется по политике `privacy.kb_pretraining_retention_days` с механизмом платформенного пола (D59); `kb_entries`/`kb_sources` несут `#[PersonalData(subject: user)]` по `created_by`/`moderated_by` с действием `retain` по названному юр-основанию (аудируемость прохождения гейта инв. 61); erasure ученика физически удаляет строки предобучения и анонимизирует авторство, сохраняя строку записи. **Consequences:** перечень периметра инв. 80 в каноне признаётся неполным — расхождение уходит входом P0.15; значение срока хранения приходит вердиктом P0.13, до вердикта пол = 0 при РАБОТАЮЩЕМ механизме (число самовольно не назначается); удаление модератора становится невозможным без потери доказательства модерации — это осознанная цена аудируемости

## Почему

`kb_pretraining_completions` есть person-level факт обучения несовершеннолетнего БЕЗ школьного скоупа (`unique(student_id, topic_id)` глобален), то есть ровно класс `idt_knowledge_map`, который периметр инв. 80 перечисляет; префикс `kb_` не входит ни в один шаблон перечня, поэтому grep-линтер её не увидит — воспроизведение дефекта F-90 `CONFIRMED` буквально. Реестр держит полноту arch-тестом по атрибуту `#[PersonalData]` (D53) — контур без обработчиков красит тест P5.4. RAG:— (repo-grounded: `docs/03_Dev/Database_Schema (Edufy).md` §5 инв. 77/80; `findings/canon-revision-audit.md` F-90/F-92; `plan.md` §5 D53/D59/D101/D128; `research/14-p11-knowledge-base.md` §4.11)
