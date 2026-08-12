---
id: D147
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Циклическая FK `vid_generation_jobs ↔ vid_assets` разрывается nullable-колонкой и двухфазной записью в одной транзакции; junction-таблица и `DEFERRABLE` отклонены.** `output_asset_id uuid?` nullable, `vid_assets.generation_job_id` NOT NULL, внешний ключ на `vid_assets` добавляется отдельной миграцией после её создания; порядок записи INSERT job → INSERT asset → UPDATE job.output_asset_id. **Consequences:** появляется штатное промежуточное состояние «джоба без ассета», которое обязан различать каждый читатель (правило названо в докблоке модели); разрыв транзакции даёт осиротевшую пару — против этого стоит тест «откат не оставляет ни джобы, ни ассета»

## Почему

Канон описал цикл и оставил технику открытой («nullable + отложенное заполнение vs junction-таблица — не решается на уровне дизайна»), но §9.1 уже предписывает `output_asset_id` nullable с наполнением после появления строки `vid_assets` — рамка задана, выбор внутри неё делает фаза. Junction на связи 1:1 даёт третий носитель и рассинхрон; `DEFERRABLE` избыточен, т.к. цикл уже разорван nullable-колонкой. RAG:— (repo-grounded: `findings/P12-canon-w11-content-recon.md` §B (три формулировки канона дословно), §J.2)
