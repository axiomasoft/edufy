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
AGY reviewer доступен с явно разрешённым owner opt-in; сеть, IPC и чтение хоста не изолированы.
Baseline создан, чужие untracked audit evidence сохраняются штатным `foreign_untracked=keep`.
Перед каждым новым input проверяются actual preflight и clean handoff; fallback reviewer не используется.

## Ближайший блок

**T.2 / следующий независимый outcome — I05 authority/policy design.**
I02 source-completeness design принят в `6d7ab93e9`, run `cnd-20261106T081003Z-970ef1`,
independent AGY GREEN. I01/I02 не повторять. I03 требует реальных исторических inputs M1–M6. SchoolOrg retained group membership принят
в ограниченном scope и сохранён в `e65873b10`; см. validation-map. По DAG сначала проверить
реальные inputs и выбрать следующий независимый domain outcome. Готовые draft core/context/
roster/session/membership повторно не реализовывать без изменённого поведения. Inventory
остаётся partial; production report admission закрыт, counts null, preview nonconfirmable.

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
