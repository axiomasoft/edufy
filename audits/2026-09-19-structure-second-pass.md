# Edufy — второй проход: структура и защитные проверки

Дата: 2026-09-19. Дополнение к [исходному аудиту](2026-09-19-edufy-audit.md) и [структурному обзору](2026-09-19-structure-and-naming.md). Проверен текущий код, включая untracked. Продуктовые файлы не изменены, DB-тесты не запускались. Ниже четыре новые структурные находки и один функциональный дефект, обнаруженный при проверке структуры. Нумерация продолжает исходный аудит.

## F19 · Major · Запрет изменения юрисдикции исполняется после SQL

**Доказательство:** [GovernmentServiceProvider](../Modules/Government/src/GovernmentServiceProvider.php):71–75 регистрирует SchoolJurisdictionWriteGuard через DB::listen. [SchoolJurisdictionWriteGuard](../Modules/Government/src/Application/Ministry/SchoolJurisdictionWriteGuard.php):13–43 выбрасывает LogicException для UPDATE org_schools ministry_id вне SchoolJurisdictionService::transfer. [Установленный Laravel Connection](../vendor/laravel/framework/src/Illuminate/Database/Connection.php):799–823 сначала выполняет runQueryCallback, затем logQuery; QueryExecuted отправляется в logQuery на строке 913. [School](../Modules/SchoolOrg/src/Domain/Models/School.php):14–29 не содержит pre-save guard.

**Сценарий:** прямой валидный UPDATE ministry_id вне owner service, на соединении без внешней транзакции и с допустимым tenant-контекстом. SQL уже выполнен и autocommit завершён к моменту LogicException; денорм изменился без истории перехода и owner event. Исключение не отменяет успешно выполненный запрос. Это статически установленная последовательность, а не заявление о проведённом DB exploit. [Тест](../tests/Feature/Government/SchoolJurisdictionTest.php):61–66 проверяет только исключение; RefreshDatabase также скрывает отличие от autocommit.

**Ремонт:** enforce до выполнения SQL; сохранить авторизованный service, audit/history/outbox и охват новых/повторно созданных соединений. Не переносить Government-импорты в Platform: ядро предоставляет узкий механизм подключения pre-execution guards, правило остаётся у владельца. Перед реализацией проверить существующие beforeExecuting hooks Platform и порядок подключения.

**Приёмка:** отдельное соединение без outer test transaction; прямой ORM и query-builder UPDATE отклонены, новая выборка подтверждает неизменность ministry_id и истории; разрешённый transfer атомарно меняет денорм+историю+event. Проверить rollback и повторное соединение. Владелец предметного правила: P13.2, исполнение текущего P13 движется — не объявляется дефектом формально закрытого пункта.

## S07 · Minor · Runtime и проверки независимо извлекают реестр из Markdown

**Доказательство:** [PlatformServiceProvider](../Modules/Platform/src/PlatformServiceProvider.php):61–73 извлекает первый fenced JSON регулярным выражением из 19_MODULE_MAP.md для EventRegistry. Аналогичные readers есть в [ModuleRegistryConsistencyTest](../tests/Arch/ModuleRegistryConsistencyTest.php):5–10, [TableOwnershipRule](../tests/Arch/Rules/TableOwnershipRule.php), ClubJournalContractsTest, ClubVettingContractsTest и EventRegistryIntegrityTest.

Один и тот же формат парсится несколькими реализациями; изменение документа/формата требует синхронного ремонта runtime и разных проверок. Нельзя утверждать, что docs отсутствуют в production: такой сценарий не проверялся. Inline JSON пока является принятым источником истины, его перенос — явное решение, не автоматическое «улучшение».

**Ремонт:** один валидирующий reader принятого формата с понятными ошибками; runtime и tooling используют его без bootstrap приложения. Если нужен генерируемый runtime manifest — сначала зафиксировать канонический источник и generator/check, не оставлять две независимо редактируемые карты. Проверить missing/malformed/duplicate registry entry и независимыми fixtures доказать, что reader не подтверждает сам себя. Этап E01.

## S08 · Major, конкретизация S03/S05 · Lifecycle-ядро зависит от внутренних моделей продуктов

**Доказательство:** [CommunicationsRetentionGuard](../Modules/Platform/src/Infrastructure/Lifecycle/CommunicationsRetentionGuard.php):7–14 импортирует File, HeldMessage, ModerationRecord, Report, Sanction и два Domain enum соседних модулей. Методы знают таблицы msg_held_messages/msg_moderation_records и обходят BelongsToSchoolScope для Moderation. Карта модулей требует Platform.depends_on=[]; Files/Messenger/Moderation сами зависят от Platform.

Это конкретная обратная зависимость ядра и цикл на уровне модулей, а не просто некрасивые imports. Изменение модели жалобы/санкции затрагивает общий механизм удаления данных. Механическое удаление guard опасно: он сохраняет активные жалобы, sanctions, legal hold и вложения итогового журнала.

**Ремонт:** Platform владеет оркестрацией и узким контрактом защитных фактов; владельцы регистрируют adapters через composition root. Чтение чужих моделей остаётся у владельца. Unknown/error не должны автоматически разрешать purge. Проверить прежние причины удержания, tenant/platform операции и полный граф; не исправлять расширением Deptrac allowlist. Этап E13d.

## S09 · Minor · Проверка соответствия карты не сверяет реальные разрешённые рёбра

**Доказательство:** [ModuleRegistryConsistencyTest](../tests/Arch/ModuleRegistryConsistencyTest.php):13–41 проверяет 21 запись, PSR-4 путь, наличие строк name: Module и name: ModuleContracts в YAML, затем порядок depends_on самого JSON. Она не сравнивает ruleset Deptrac с depends_on и не ищет незарегистрированные каталоги/PSR-4 в обратную сторону.

Уже имеется расхождение: [deptrac.yaml](../deptrac.yaml) разрешает Moderation → BillingContracts, но [19_MODULE_MAP](../docs/03_Dev/design/19_MODULE_MAP.md):108 не содержит Billing в depends_on Moderation. Наличие этого расхождения не означает, что весь Deptrac зелёный: исходный аудит зафиксировал 422 нарушения.

Дополнительная точка роста: [MakeModuleCommand](../Modules/Platform/src/Presentation/Console/MakeModuleCommand.php):53–56 регистрирует только Composer/providers и сообщает ready; module map/Deptrac не обновляет. Односторонняя проверка не обнаружит такой лишний модуль. Это не основание создавать модуль в живом дереве для пробы — достаточно отдельного fixture.

**Ремонт:** сравнивать нормализованные множества модулей и межмодульных рёбер, отдельно объяснить узкие принятые shared/port layers (SchoolTenancy, TransferNotificationPort и т. п.). Добавить negative fixtures: лишний модуль, запрещённое ребро, цикл, public contract → internal model. Не ослаблять граф ради текущих импортов. Этап E01; исправление самих зависимостей — E13; generator completeness — E14a.

## S10 · Minor · Архитектурное discovery привязано к одной глубине каталога

**Доказательство:** [DataLifecycleCoverageTest](../tests/Arch/DataLifecycleCoverageTest.php):20 допускает лишь /src/Domain/Models/. Вложенные ContentStudio Domain/Content/Models и Domain/Knowledge/Models пропускаются. Проверка subject carrier на строке 62 для них не исполняется. Например [CntScript](../Modules/ContentStudio/src/Domain/Content/Models/CntScript.php):15 содержит PersonalData(subject: 'user'), но [миграция](../Modules/ContentStudio/database/migrations/2026_09_19_100140_create_cnt_scripts_table.php):18–28 содержит approved_by и не содержит user. Ещё четыре Content-модели используют тот же subject.

Имеющиеся регистрации erasure handlers не означают отсутствия ошибки discovery, но и пропуск проверки **не доказывает** фактическую утечку либо неработающее удаление. Дополнительно TenantScopeCoverageTest использует неглубокий glob; там schema-driven часть может дать ложный отказ, а не молчаливый пропуск.

**Ремонт:** единое recursive discovery по PSR-4/классам, без требования уплощать правильные предметные подкаталоги. Сначала согласовать семантику PersonalData.subject: реальная колонка либо явно описанный indirect resolver; не добавлять фиктивную колонку user и не считать approved_by автоматически единственным субъектом персональных данных. Проверить nested fixture, все реальные annotated models, retention+erasure registration и subject resolution. Этап E13d.

## Границы второго прохода

Это прицельная проверка change amplification, инфраструктурных контрактов и слепых зон тестов, не новый полный построчный аудит. Длинные providers, похожие DTO и вложенные предметные папки сами по себе не признаны дефектом. Универсальный CRUD, новый общий Service-слой и массовое уплощение структуры не предлагаются.

Все F01–F19, S01–S10 и Q01–Q03 распределены по [пакету исполнения](2026-09-19-execution/README.md); статусы ремонта находятся только в его [трекере](2026-09-19-execution/progress.md).
