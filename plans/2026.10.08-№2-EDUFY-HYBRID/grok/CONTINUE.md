# Продолжение исполнения static review C — 2026-10-16

Работай от текущего HEAD ветки feat/edufy-hybrid-2026-10-08.
Задача владельца — исполнить review-C-static-2026-10-16.md. Последнее уточнение:
в рамках отчёта; новые независимые находки записать для новой сессии.
Это продолжение программы, не разрешение D или self-acceptance C6.2.

Читай plans/ACTIVE.md → grok/README.md → status.json → голову handoff.md →
grok/results/review-C-static-remediation-2026-10-16.json. Не повторяй выполненный
StartSession repair и native AI→Commerce contour из предыдущего CONTINUE.

Уже проверены F01/F13/F14/F17; частично F02/F04/F10/F12/F18. Gate
 g162716137733 PASS:15services, isolation15,DB70. Остаток точно указан в result.
Следующий unit: F04 generic WireKernel replay. Авторизация результата и canonical
actor binding должны предшествовать stored return; свежий credential того же actor
должен работать, different actor/current revoke/unavailable — отказ до mutation.
Править packages/wire source и owning consumers, не vendor. F05 остаётся отдельным
обязательством: durable owner-local command registry, atomic local mutation+receipt,
retention; запрещено заворачивать сетевые owner calls в общую registry transaction.

Следом F06 mandatory Moderation inbox (не выдать AI parent inbox за staff delivery),
F07/F08/F09/F11/F12/F15 по adopted contracts, F02 lease execution/reconciliation,
F10 attested history coverage и F18 assertion mapping. Не выбирать новый payout
provider (F16); cross-owner AI principal deferred by owner. Подтверждённая service
authentication не закрывает holder authority F03. Реальные LLM/voice/SocKit отсутствуют.

Tests: только php tools/bin/test <service> [filter] с хоста для affected modules;
committed fixtures там, где worker/owner reads требуют SQL level0. Runtime DB
изолирован runner; не ослаблять tenant/FSM/grants, не менять role connection limits.
Scoped tests first; не повторять неизменённые suites ради docs. Gate/DB/suites
не запускать параллельно. Код не менять во время gate. Commit/push по README,
closing full — только при действительном закрытии итерации в configured worktree.
Существующее удаление Chatom link и untracked source review не stage/restore.

Результаты прежних checkpoints в handoff/history — история, не новое задание.
