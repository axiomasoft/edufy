# Edufy: текущая работа

> Актуализация 2026-11-06: владелец разрешил baseline и доработку SKM. Baseline
> `129442d5c`; в SKM `fce72271d` добавлен отдельный opt-in для AGY reviewer с явно
> неограниченными сетью/IPC и чтением хоста. Невключённый режим остаётся закрытым.
> Native `foreign_untracked=keep` сохраняет audit evidence; итоговые допуски и
> результаты проверяются по текущему run, а не по историческому состоянию ниже.

Работаем в существующем [ECOSYSTEM-EVOLUTION](plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/plan.md).
**Начинать с [полного остатка](plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/remaining.md).**
Там разделены старый TARGET-ARCH,32 новые карточки и13 legacy HYBRID outcomes; видны
готовые части, незакрытые результаты, внешние зависимости и конечные7 outcomes текущего T.2.
[История](plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/progress-history.md) и
[проверки](plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md) сохраняются вне очереди.

## Подготовленный запуск через SKM orch

[Промпт координатора](plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/START-ORCH.md) ·
[пакет и условия запуска](plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/README.md) ·
[47 итераций](plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/ITERATIONS.md).
Используется штатный `swissknifeman orch conduct run --input`, без нового native плана/controller.
Ревизия 2026-11-06: `inputs-v2/` + `options-*-v2.json` + scenario `full`.
Основная сессия `gpt-6.1-terra` управляет conductor; executor/corrections — `gpt-6.1-sol/xhigh`,
обязательный reviewer — `antigravity/gemini-4-argon-high/high` (Argon 4 через agy).
Текущий SKM отказывает AGY reviewer (`LAUNCH_REFUSED`); нужна готовая native reviewer/model
admission у владельца SKM. Также остаётся WORKTREE_DIRTY: текущий dirty код должен попасть
в разрешённый clean baseline; после no-commit run нужен clean handoff. До снятия обоих blockers
только validation/dry-run. Fallback reviewer и staging/commit/stash/reset этим поручением не разрешены.

## Ближайший блок

**T.2 — SchoolOrg retained dated class/group membership intervals snapshot.**
Сначала прочитать текущие карточку T.2, её validation selection и
[последний Journal source contract](docs/03_Dev/design/28_JOURNAL_CLASS_TERM_SESSION_INVENTORY.md).
Готовые draft core/context/roster/session inventory не реализовывать и не проверять заново
без изменённого поведения. Inventory остаётся partial; production report admission закрыт,
counts null, preview nonconfirmable. Следующий reader не закрывает policy/authority/closure.

## Порядок работы

Самостоятельная Edufy разработка идёт первой; внешние
[package integrations](plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/package-integrations.md) — в финале.
Работать по исходным DoD; фиксировать, какой оставшийся outcome завершён. При реальном blocked
input брать независимый результат из remaining.md. Новый master plan/controller не создавать.
Scoped checks — по Test_Strategy и affected consumers; unchanged GREEN не повторять.
Сохранять чужой worktree; без upstream edits, pin/lock updates, staging/commit/merge/deploy.

TARGET-ARCH не текущая очередь: P8.3/C2 blocked/unaccepted, P8.4/C3 todo/result=null.
Исторические результаты, бюджеты и запреты cleanup сохранены; поиск originals/backups,
полные closure/images/release campaigns и повтор очистки isolation cache не возобновлять.
