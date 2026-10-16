# Промпт новой сессии — static review C, F08a

Продолжи исполнение `plans/2026.10.08-№2-EDUFY-HYBRID/grok/review-C-static-2026-10-16.md` от текущего HEAD ветки `feat/edufy-hybrid-2026-10-08`.

Прочитай `plans/ACTIVE.md`, голову handoff, status.json, запись F08 в `grok/results/review-C-static-remediation-2026-10-16.json` и `grok/review-C-static-execution-rules.md`. **Одна законченная часть, затем commit/push и стоп.** Не продолжай весь остаток отчёта одним циклом.

Выполни только **F08a: usable human hold в Government prescreen adapter**. Начни с `modules/government/Government/src/Infrastructure/Clients/Moderation/HttpPrescreenPort.php` и текущего vetting FSM. Adapter требует complete=true для любого verdict, но настоящий Moderation возвращает complete=false для active/current held verdict. Сохрани валидные prescreen/case IDs и получи восстанавливаемый human hold, который сам не даёт approval. Incomplete allow, stale/inactive verdict и malformed/missing held ID остаются закрытыми. Проверь передачу сохранённого case в существующий FSM; добавь только необходимые проверки.

Не реализуй одновременно documentary basis revision, Files prepare/K2, Gov rebuild/export, remaining F05 или весь F12. Это отдельные части. Не объявляй весь F08 закрытым после adapter branch. Если узкое исправление потребует frozen-contract change, сохрани конкретный разбор вместо подмены протокола.

Уже проверены F01/F04/F06/F13/F14/F17. F06: current school admin/director native inbox через реальные Moderation/Notifications/Identity/School, gate g181816580582 PASS all15/isolation15/DB70. F05 Commerce verified; Notifications/Platform verified portions: runtime3/39 и3/30, gate g185647758589 PASS all15/isolation15/DB70. SHA текущей части — HEAD ветки; сверить git log и remote, handoff/result содержат evidence. Не повторяй завершённые suites без новой причины.

F05 целиком partial: Files/Moderation/School требуют IO preparation. Остальные findings перечислены в result, на них эту сессию не расширяй. A01/A02 — независимые дефекты test helpers в `grok/review-C-static-additional-2026-10-16.md`; общий код здесь не исправлять. Реальные LLM/voice/SocKit/payout protocol отсутствуют; cross-owner AI principal отложен владельцем. Не подменять их doubles, service bearer, чужой audience или forwarding cookies.

Tests — `php tools/bin/test government [filter]` с хоста, scoped first. Перед общим gate проверь затронутую isolation/CDA. Source freeze во время tests/gate; DB/suites не параллелить. Перед push — обычный зелёный `tools/bin/gate HEAD --suites`; full не нужен для этой малой части. Сохрани unrelated deletion `.composer-opt/chatom/packages/core` и untracked исходный review. C4.2 pending19; C6.2 не принята, D не начинать.

В конце: результат, test/gate evidence, SHA push, конкретный остаток F08 и промпт следующей одной части. Ориентир реализации и узких проверок — до 25 минут; при росте объёма соседние подзадачи не начинать.
