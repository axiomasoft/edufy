---
id: D57
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Guard retention'а материализуется на строке файла:** `att_files.retention_hold_until timestamptz?` + `retention_hold_reason str(30)?` (`investigation`/`academic_archive`/`legal_hold`), которые пишет ВЛАДЕЛЕЦ контура через `Files\Contracts::hold()/releaseHold()` в момент события, а не вычисляет джоб задним числом. Партиционирование `att_files` при этом **запрещено**: retention файлов — tombstone, `DROP PARTITION` уничтожил бы саму строку-факт. **Consequences:** каждый контур, ставящий hold, обязан вызвать контракт — контур, пришедший позже (`msg_` в P10), до своей волны hold'ов не ставит, и это названо явно; платим этой дисциплиной за то, что ночной джоб читает одну колонку вместо транзитивных подзапросов на каждого кандидата

## Почему

Прямая директива F-13 («материализовать guard-признак на строке файла») + два невыразимых предиката канона: инв. 56 требует признака «вложение к финализированной записи», носителя которого нет, а guard «санкция, разрешённая < `investigation_hold_days` назад» невыразим — у `mod_sanctions` нет колонки `resolved_at`. RAG:— (repo-grounded: `findings/canon-revision-audit.md` F-13; `findings/P5-canon-w4-files-notifications-recon.md` §J-17/§J-18; `docs/03_Dev/Database_Schema (Edufy).md` §0/§5 инв. 56/57)
