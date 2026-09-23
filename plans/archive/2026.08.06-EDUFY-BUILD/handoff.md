# HANDOFF — 2026-09-23 — after archive

**Next:** terminal: план закрыт

| Параметр | Значение |
|:--|:--|
| Batch | n/a |
| Model class | implementation |
| Effort | low |
| Capabilities | — |
| Context | continue-root |
| Суть | Каталог в `plans/archive/2026.08.06-EDUFY-BUILD/`; `plans/ACTIVE.md` = `—`. |

```text
план закрыт — 2026.08.06-EDUFY-BUILD архивирован; следующего task:plan-* по этому ID нет
```

**Done:** Владелец допустил архив (D252). Каталог перенесён. Carry-forward MISSING 0. Свод P15.3: 114=102✅+8🟠+4🟡; A 56; B 16=14+2; реестры 94 (CN L=63, L_archive=0). Продукт на HEAD `c607147` не green.

**Remaining:**
1. **План-преемник презентационного слоя (D189)** — HTTP-API/UI вне периметра; вход `docs/03_Dev/API_Endpoints (Edufy).md`.
2. **Волны без производителя:** `crs_`, `lsn_`, `tut_`, `lib_`, `prg_` — P0.15 A1.
3. **G9** (F-16) — нагрузочный прогон 10× пилота.
4. **D235** — таблица API/UI, backup+restore drill, внешние start/release-gates.
5. **P16.16 release:** 4 suite failures; PHPStan 37 `edufy.tableOwnership.dynamic`; Pint 3 Government tests; hosted CI **NOT_RUN** на `c607147`. Не продукт-GREEN.
6. **P15.2 CN labels:** 63 позиции без H/W в Completion Notes; `artifacts/P15.2-execution/reconciliation-table.md` (не дописывать).
7. **D97** — сторона `ai.agent_autonomy.*` vs F-56.

**Sources of truth:** `plans/archive/2026.08.06-EDUFY-BUILD/`; `decisions/D252-owner-archive-admission.md`; `artifacts/P15.3-execution/verification.md`; `artifacts/P16.16/verification.md`.

**Open risks:** продуктовый GREEN и hosted CI — отдельные носители после архива плана.

**Workarounds/Deferred/Open questions:**
- workarounds: D252; полный `plan-lint` на этом дереве не завершился в бюджет CPU (>6 мин, 98%) — не PASS
- deferred: suite/PHPStan/Pint/CI; D189; волны; G9; D235; D97
- open_questions: —
