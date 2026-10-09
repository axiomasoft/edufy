# D — Проверка изоляции и готовности

Конкретные шаги/файлы/проверки/откат: [итерации Grok D](../grok/04-D.md).

Все срезы `planned`. Вход: результаты A/B/C каждого профиля. Component GREEN не закрывает заблокированную настоящую интеграцию.

## D1 — Репетиция модульной работы и CI

**Владельцы:** Platform tooling/CI + module owners. **Зависимости:** A5 и соответствующие B/C.

Провести репетиции из [testing-and-agents](../testing-and-agents.md): Journal без соседних сервисов, Government без school bootstrap, согласованное изменение обеих сторон контракта. Сверить manifests с actual boot/SQL trace. CI выбирает impacted modules/contracts/compositions; неизвестную связь не игнорирует. Полный E2E не требуется для каждой локальной правки.

**Готово:** проверенные команды/results для 21 модулей и 15 profiles; task ограничен путями/контрактами; нулевой discovery и несовместимый contract не дают GREEN.

**Проверка:** scoped/negative SQL/import, previous/current artifacts, параллельные TEST_RUN_ID. **Откат:** адресное исправление CI без удаления границы/изоляции.

## D2 — Интеграции, отказы и бюджет БД

**Владельцы:** owners сценариев + Platform. **Зависимости:** соответствующие B/C.

Проверить реальные chains school→government; vetting→files/moderation; AI↔commerce→content; community→moderation→notifications; academy→school; public/admin→owners; lifecycle всех carriers. K1/K2 и transport проверяются под настоящими ролями. Inject kill/reclaim/reconnect/duplicate/reorder/missing owner/delayed reply/version mismatch/scan revoke/merge/credit races.

На dataset из A1 измерить p95/throughput, CPU/I/O/connections/lock waits/backlog, применить заранее зафиксированные budgets. Пустая БД не доказывает масштаб. Report/AI worker limits защищают интерактивный контур от исчерпания общей PostgreSQL.

**Готово:** адресные results критичных invariants, определённые uncertain external outcomes и recovery; no-loss/exactly-once не заявляются сверх доказанного. **Проверка:** fault/concurrency/load records с воспроизводимой конфигурацией. **Откат:** owner protocol/limits; сбойный capability закрыт, не обходит grants.

## D3 — Артефакты и раздельные релизы

**Владелец:** build/deploy + owners. **Зависимости:** A3/B protocols, D1 и readiness profiles.

Расширить existing immutable build: runtime composition/schema range, contracts/catalog, private package provenance, раздельные digest/cache/storage. Проверить N/N+1 producers/consumers, K1/K2 signatures, pending payloads и drain/restart HTTP/workers/schedulers. Отдельный migrator, ограниченные env/secrets по профилю.

**Готово:** каждый сервис обновляется/откатывается при совместимых contracts/schema без обязательного рестарта соседей; package blockers видны. Code rollback не делает destructive DDL.

**Проверка:** committed build, cold/cached boot, mixed versions, pending replay после rollback, fake/broad-role denial. **Откат:** предыдущий digest с expanded schema/compatible decoder; incompatible deploy отвергается до переключения.

## D4 — Установка, восстановление и handoff

**Владельцы:** Platform/deploy + owners. **Зависимости:** D1–D3 и обязательные behavior gates существующих продуктов.

На disposable environment выполнить clean install всех профилей, reference bootstrap и восстановление общей БД. Проверить pause/resume delivery, reconciliation credit/file/lifecycle/audit. Удалить временные entrypoints/flags/legacy exceptions после подтверждённой замены. Обновить passports, quickstart, ADR/contracts, ACTIVE/status и незавершённые product obligations.

**Готово:** воспроизводимы module-only работа и integrated стенд; structure/behavior/release states раздельны. Library/Tutoring не объявлены готовыми продуктами. SocKit и прочие реальные blockers не позволяют закрыть зависимый gate и программу целиком.

**Проверка:** install/recovery logs, versions, 21 modules/15 profiles/all ledger edges/33 FOUNDATION obligations. **Откат:** disposable backup/restore; текущие dev/prod данные не сбрасываются. Подготовка архитектуры не означает публикацию продукта пользователям.
