---
id: D81
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Два носителя состояния членства связываются CHECK'ом, единственность активного — partial-unique, запись — единственным путём.** (а) CHECK `is_active = (status IN ('pending','active'))` (форма — вердикт P0.6/F-22; молчит → эта редакция + запись в Completion Notes); (б) partial unique `(club_id, student_id) WHERE is_active = true` дословно по enforcement-реестру инв. 85; (в) `Clubs\Contracts\ClubMembershipService` — единственный write-путь, прямой `Model::update` ловится контракт-тестом. Осознанное следствие: БД начинает enforce'ить и запрет второй НЕТЕРМИНАЛЬНОЙ строки, который канон держал прозой Guard'а `club.request`

## Почему

F-22 `CONFIRMED`, дословный сценарий: «сервис исключения пишет `status='removed'`, но не обновляет `is_active` — строка остаётся активной в индексе, повторная запись падает с unique violation при отсутствии реального членства». Приём единственного write-пути — D64. RAG:— (repo-grounded: `findings/P7-canon-wd2-clubs-recon.md` §G.5/§B.3)
