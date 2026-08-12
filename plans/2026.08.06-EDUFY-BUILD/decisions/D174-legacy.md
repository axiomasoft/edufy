---
id: D174
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Подбор сегмента библиотеки для режима `library_assist` идёт ДЕТЕРМИНИРОВАННЫМ путём `kb_topic_id → cnt_courses.kb_entry_id → cnt_modules(status = published) → vid_assets(asset_type = video_clip)` через read-порт `ContentStudio\Contracts\LibrarySegmentPort`; similarity-подбор запрещён; пустой результат = честная деградация в `audio_only`.** **Consequences:** дефолтный режим продукта становится реализуемым (канон требовал «подбор готового сегмента», не описав пути ни в одном документе); при пустой библиотеке (нет держателя счёта batch-производства, OQ-30) real-time tutor работает как голосовой без видео — граница названа, а не замаскирована подстановкой случайного ролика; прямой запрос `AiCore` к таблицам `cnt_`/`vid_` запрещён arch-тестом

## Почему

`vid_assets` не несёт ни одного адресуемого признака темы (`module_id`, `scene_id`, `asset_type`, `storage_ref`, `duration_seconds`, `mime_type`, `generation_job_id`) — WI-4. Детерминизм выбран по той же причине, что у `KbResolver` (док 13 §4): воспроизводимость обязательна для аудита и разбора жалоб, а top-k по похожести недетерминирован. RAG:— (repo-grounded: `14_CONTENT_PIPELINE.md` §1.9; `15_REALTIME_TUTOR.md` §3.1; `findings/P14-canon-realtime-voice-recon.md` §E WI-4; `research/17-p14-interactive-ai-layer.md` §4.5)
