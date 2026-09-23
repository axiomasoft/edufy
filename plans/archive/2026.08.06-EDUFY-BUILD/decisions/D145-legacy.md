---
id: D145
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Повтор генерационной джобы — НОВАЯ строка `vid_generation_jobs`, а не инкремент `attempt` в существующей; значение `retrying` означает «упала и перевыставлена».** Новая строка несёт тот же `module_id`/`scene_id`/`job_type`, `attempt = prev + 1`, собственный `ai_task_id`; потолок попыток — ключ `content.max_job_attempts`. Идемпотентность держит **слот `ai_task_slots`** фазы P8 (subject — строка `vid_scenes`), собственный partial-unique на `vid_generation_jobs` не заводится. **Consequences:** строк джоб становится больше (по одной на попытку) — платим этим за сохранность следа биллинга каждой попытки; все пять значений enum'а канона сохраняют смысл, ни одно не выбрасывается и не добавляется; расхождение W11-8 фиксируется в Completion Notes P12.4 и уходит входом P0.15

## Почему

Канон дал `attempt smallint=1` и статус `retrying`, что читается как инкремент в той же строке, но инв. 63 требует `ai_task_id` NOT NULL односоставным, а инв. 41 (DP-06) предписывает «retry = НОВЫЙ прогон» — инкремент затирает `ai_task_id` первой попытки и рвёт след биллинга. Расхождение найдено при детализации (разведка его не называла). RAG:— (repo-grounded: `findings/P12-canon-w11-content-recon.md` §A `vid_generation_jobs`, §E инв. 63; `phases/P8.md` items P8.3; `plan.md` §5 D94)
