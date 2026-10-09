# A — Границы всех контуров и рабочая среда

Ред. 4: механизм A2 заменён ADR-006 (`apps/<service>` + `modules/<service>/<Module>`), APP_RUNTIME ниже — история.
Текущие конкретные итерации для Grok: [P0/A2–A5](../grok/01-A.md).
Историческая детализация ниже сохраняет контракт фазы; scope/передача — Grok README.

Текущий статус — [status.json](../status.json); принятая исполняемая
[детализация](../execution/A-detail.md) и её независимое
[ревью](../execution/A-detail-review.md). Вход: [план](../plan.md), [contracts](../contracts.md), [тестирование](../testing-and-agents.md), [FOUNDATION](../foundation-reconciliation.md). Выход: самостоятельная композиция и среда разработки всех 15 profiles. Business readiness проверяется в B/C.

## A1 — Атрибуция и новый канон

**Владельцы:** Platform/composition и каждый domain owner. **Зависимости:** нет; старый P5.5 не блокирует начало.

Сверить worktree с inventory; сохранить unrelated изменения. Из импортов, FQN/DI, SQL, migrations, packages, routes/events, FSM/lifecycle/settings собрать ledger фактических связей всех 21 модулей. Для каждой: source location, owner, current atomicity, target API/event/local/K1/K2, owning slice и проверка. Отдельно исследовать связи вне declared DAG. Провести адресный baseline существующих ключевых кейсов с честными RED/blocked/static.

Создать canonical machine manifests модулей/сервисов/таблиц/контрактов. JSON-вставку `19_MODULE_MAP.md` сделать генерируемым представлением. Plan catalog — вход выбранных границ, не второй runtime registry. Обновить ADR deployment/shared-DB и нормативные изменения INV-83, event retry, auth/Files/module tests. Распределить 33 FOUNDATION obligations; историю не переписывать. По ledger оценить последующие PR и зафиксировать dataset/budgets до нагрузки.

**Готово:** 21/21 modules, 15/15 profiles, все найденные объекты/связи атрибутированы; нет необъяснённой категории shared. Для изменяемых инвариантов записаны old/new requirement и тестовый переход. Package gaps привязаны к потребителям.

**Проверка:** manifest validator, migration/provider/SQL discovery, ручная проверка динамических путей. **Откат:** revert manifest/канона до исполнения зависимых срезов; бизнес-данные не меняются.

## A2 — Bootstrap всех профилей

**Владелец:** composition/Platform + owners providers. **Зависимость:** A1.

Реализовать APP_RUNTIME/APP_PROCESS и закрытый состав providers/packages/routes/commands/handlers/policies/morph/FSM/lifecycle. Разделить kernel и Platform service provider. Schema metadata не требует чужих executable classes. Убрать глобальный AzGuard/package discovery. Подготовить transport entrypoints по назначению profiles, без полной разработки UI.

Boot не требует работающего соседа. Ещё не переведённая операция явно unavailable/not-implemented; production никогда не переключается на all-provider/fake fallback. Component composition использует объявленные doubles; реальные adapters добавляются в B/C.

**Готово:** все 15 profiles проходят cold/cached composition smoke для своих process roles; неизвестный runtime/чужой provider/ORM отвергается. Skeleton не получает business GREEN.

**Проверка:** boot matrix, registration trace, import/autoload guards, cache roundtrip. **Откат:** composition PR в рабочей ветке; неисправный профиль не выпускается с fallback.

## A3 — Схемы, роли и ресурсы

**Владельцы:** DB/composition + owners. **Зависимости:** A1 и manifest A2.

Ввести schemas/roles из boundaries, атрибутировать root/package/technical tables, убрать ненужные cross-service FK/cascades, сохранить локальные FK. Подготовить точки K1/K2 без временных broad grants. Разделить migrator/runtime, privileges/default privileges, cache/session/queue/storage namespaces. Новую чистую схему проверять на одноразовой БД; dev данные и dirty migrations не уничтожать.

**Готово:** owner migrations не подтягивают все домены; runtime выполняет owned CRUD и получает denial на чужие данные/DDL. Общая чистая установка воспроизводима. Capability, ожидающий B2/B3, остаётся blocked вместо выдачи доступа users/files.

**Проверка:** PostgreSQL 16 install/grants matrix, sequences/functions/PUBLIC privileges, package migration discovery. **Откат:** пересоздание только disposable test targets; code rollback не требует destructive DDL.

## A4 — Изолированный runner

**Владелец:** Platform test tooling; fixtures — module owners. **Зависимости:** A2/A3.

Расширить существующий безопасный runner режимами module unit/application и service component. Module mode загружает только owning module и closed kernel; service mode — свой состав. По V3 PostgreSQL cases связанных local данных используют необходимую настоящую схему owning service с включёнными FK. Reference fixtures не заменяют эти доказательства. Подготовить owner migration sets, technical fixtures, contract doubles и actual trace. Существующие тесты переатрибутировать по поведению; сохранить ссылки на FOUNDATION cases.

**Готово:** 21 модуль имеет собственный запуск, Library/Tutoring помечены skeleton. Journal/Government проверяются одновременно без foreign providers/migrations и коллизий ресурсов. Нулевой discovery не даёт PASS.

**Проверка:** два модуля и два запуска одного модуля параллельно; dev DSN/чужой TEST_RUN_ID отвергнут; production config отвергает fake. **Откат:** tooling PR без отключения resource guard.

## A5 — Контракты и задания агентам

**Владельцы:** producer/consumer owners + CI. **Зависимости:** A1/A4.

Ввести versioned wire schemas/errors/idempotency, producer states, consumer expectations и task envelope. Impact graph строится из ledger; каждая связь получает owner slice B/C. Doubles имеют reject/unavailable/timeout/stale сценарии. Предыдущие contract artifacts независимы от DTO текущего checkout.

**Готово:** contract break и foreign import реально останавливают проверку; task ограничен путями и контрактами. Все 15 profiles имеют structure result; unfinished behavior отмечено отдельно. Общая рабочая среда готова всем контурам.

**Проверка:** намеренная несовместимость provider/schema, неизвестная связь impact graph, consumer tests через настоящий outbound adapter. **Откат:** согласованная версия fixture/contract/CI; ложный compatible artifact не публикуется.
