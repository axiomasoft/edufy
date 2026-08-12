---
id: D28
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Единственность активного членства держится partial-unique-индексом, а не только сервисом.** Вердикт D12 EDUFY-2 (реестр §5: инв. 75 `WHERE is_active = true`, инв. 92 `WHERE status IN ('active','academic_leave')`) ПОБЕЖДАЕТ прозу DP-12 TR-2 «DB-unique не ставится — запретил бы re-enrollment»: `left`-строки вне индекса, поэтому re-enrollment остаётся легальным. Сервисная проверка сохраняется как второй рубеж. **Consequences:** DP-12 TR-2 в каноне остаётся исторической формулировкой (DP-тексты не переписываются, D13 EDUFY-2) — расхождение прозы и реестра фиксируется здесь, чтобы исполнитель не выбрал сторону наугад

## Почему

Чисто сервисная проверка «нет активного эпизода» не выдерживает гонку параллельных INSERT; риск был назван pre-mortem'ом канона (кластер К-3 → М-3) и адресован P6.3, который и вынес вердикт D12. RAG:— (repo-grounded: `docs/03_Dev/Database_Schema (Edufy).md` §3.16 + §5 enforcement-реестр 75/92; `findings/P2-canon-w1-identity-recon.md` §F.1/§I п.8)
