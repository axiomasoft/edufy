# P15.2 — сверка «реализация ↔ канон»

**HEAD:** `c607147c8937a054f8e063a50eef63dfbe9c70df` (P16.16 measurement baseline)  
**D250:** repo-grounded сводка по state + `*-execution/verification.md`; full suite не гейт item'а.

## Счёт

**94 позиций** реестров D91/D102/D116/D129/D142/D152/D168/D181 (13+11+15+13+12+9+10+11).

| Метрика | Значение |
|:--|--:|
| позиций всего N | 94 |
| с вердиктом M | 94 |
| без явной метки H/W в Completion Notes исполнителя L | 63 (см. Pending Work в `reconciliation-table.md`) |
| расхождений статуса закрытия волны K | 0 |

Полная таблица «позиция → item → вердикт → состояние канона → форма P0.15 × факт»: **`reconciliation-table.md`** (генератор: `build_reconciliation.py`).

## Исходы по scope

1. **Реестры расхождений P7–P14** — все 94 позиции имеют строку сверки; вердикт восстановлен из D-legacy адресатов, recon findings, Completion Notes и execution artifacts (без задней дописки в закрытые items).
2. **Двойной адрес (волна + P0.15)** — колонка «форма P0.15 × факт» в таблице; нормативные исходы P0.15 в `findings/P0.15-class-a-registry-outcomes.md`; класс B — `P15.1` (`artifacts/P15.1-execution/verification.md`).
3. **A1 волны** (`lsn_`/`lib_`/`crs_`/`prg_`/`tut_`) — производитель в периметре не появился; вердикты P0.15 A1 остаются в силе (см. reconciliation-table §A1).
4. **`19_MODULE_MAP.md`** — строка сверки без правки файла (гейт P16.10/P16.12); чтение на HEAD согласовано с P16.10 и P0.15 H-13 / W10-10.

## Validation

1. Таблица: 94 строки — `wc -l reconciliation-table.md` (секция таблицы).
2. `bash scripts/check-carry-forward.sh` — MISSING 0.
3. `bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD` — новых ERROR от диффа 0.

Строка Update Log (ядро `plan.md` не принимает §6): **2026-09-23, P15.2, сводка 94/94 реестров расхождений фаз, evidence `artifacts/P15.2-execution/verification.md`.**
