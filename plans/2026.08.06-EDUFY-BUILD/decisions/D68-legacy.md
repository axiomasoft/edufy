---
id: D68
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**`idt_student_expulsions.basis_hint` принимает значения `EnrollmentExitBasis` минус `transfer`** (`parent_decision`/`school_decision`/`graduation`/`family_education`/`unknown`/`other`) под CHECK `basis_hint <> 'transfer'`. **Consequences:** состав колонки выходит за букву §3.17 (там три значения) — расхождение фиксируется в Completion Notes P6.1 и уходит долгом P0.15; альтернатива (оставить три) делает две из пяти веток Action'а `expulsion.approve` недостижимыми, то есть `exit_basis` для семейной формы и неизвестного адреса выбытия проставить нечем

## Почему

§3.17 даёт `basis_hint` три значения, а FSM-04 §4 детерминирует по нему ПЯТЬ веток `exit_basis`. Единый источник значений вместо второго списка — прямое требование P0.6 («запрещено вводить CHECK-домены дублирующим списком там, где enum финализирован»). RAG:— (repo-grounded: `findings/P6-canon-w5-transitions-recon.md` §B.2/§D.2/§J-11; `phases/P0.md` item P0.6)
