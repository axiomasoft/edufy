# A2 — редакция 4: прежний механизм выведен из эксплуатации

Current instructions: [Grok](../grok/README.md), status.json и handoff.md.
По ADR-006 A2 выполняется заново (A2.1–A2.5: chassis, перенос модулей,
15 приложений, изоляция, образы). Таблица ниже — история редакции 3; bounded
acceptance runtime/native/owner относится к удаляемому коду.

# A2 — передано Grok, incomplete

Current instructions: [Grok](../grok/README.md), status.json и handoff.md.
Старый STOP от 2026-10-09 исторический, текущий scope — весь остаток A–D.

| Результат | Реальный статус |
|---|---|
| A1 ownership/ledger/budgets | done; не повторять |
| Runtime/owner guards, builder-derived DI | bounded acceptance сохранена |
| Native output/fresh repeat | bounded acceptance сохранена; bytes не в repo |
| Compiler/source consumers | WIP; actual whole-source acceptance pending |
| Launch/cache controller | independent review/activation pending |
| Source closures / final artifacts | 0/15 / 0/15 |
| Process pairs / cold+cached boots | 0/56 / 0/112 |
| A3–D4 | planned, 40 итераций всего остатка включая P0/A2 |

Начать с P0 свежего клона; старые stage3/inputs-8e2ebb и heavyweight scratch удалены.
Подробные steps/paths/tests/rollback: ../grok/01-A.md. Codex в этой передаче
только детализирует план и очищает obsolete files; нового implementation PASS нет.
