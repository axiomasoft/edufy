---
id: D66
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Денорм `school_id` на `idt_enrollment_leaves`, `org_class_transfers`, `idt_staff_verifications`; `idt_student_transfers` — зарегистрированное исключение allowlist'а инв. 7** с правилом видимости «строка видна школе, если её id = `from_school_id` ИЛИ `to_school_id`». Гейт: вердикт P0.10 предписал иную форму исключения — исполняется он. **Consequences:** колонка `school_id` на `idt_enrollment_leaves` добавляется additive-миграцией фазы P6, хотя таблицу создаёт P2.2 (обе — модуль `Contingent`, чужой таблицы нет): платим одной миграцией за то, что фаза P2 не реконсилируется ради колонки; строка allowlist'а требует поддержки, но без неё дыра не краснеет вовсе

## Почему

Четыре таблицы переходов не несут `school_id`, то есть просто не проверяются arch-тестом инв. 7 (P1.4). Для `idt_student_transfers` денорм невозможен по существу — строка принадлежит ДВУМ школам либо одной внешней. Приём и его цена — дословно D37/D42/D52. RAG:— (repo-grounded: `findings/P6-canon-w5-transitions-recon.md` §D.1/§D.2/§J-8; `phases/P1.md` item P1.4)
