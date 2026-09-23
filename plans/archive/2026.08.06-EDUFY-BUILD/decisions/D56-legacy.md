---
id: D56
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Привязка файла — ТОЛЬКО морф `attachable`; именованный FK (`recording_file_id` и подобные) легален лишь ДОПОЛНИТЕЛЬНО, не вместо.** Заводится реестр допустимых `attachable_type` (`Files\Contracts\AttachableRegistry`) с регистрацией в волне модуля-владельца и валидацией при привязке; детекторы — осиротевшие файлы и файлы с именованным FK при пустом морфе. **Consequences:** волны P12/P13, у которых канон объявляет прямые FK (`mkt_live_sessions`, `cnt_style_profiles`, `vid_scenes`), обязаны заполнять и морф — обязательство названо в `handoff.Remaining`; платим одной лишней записью на привязку за то, что guard retention'а и обход erasure видят ВСЕ файлы

## Почему

Guard retention'а ищет владельца транзитивно через `attachable`: файл, привязанный только обратной ссылкой, guard'ом не находится, то есть выпадает и из investigation hold, и из обхода erasure. Реестра морф-целей у `att_files` канон не имеет — в отличие от `mod_reports`, где реестр выписан явно. RAG:— (repo-grounded: `findings/P5-canon-w4-files-notifications-recon.md` §A.2/§J-9/§J-10)
