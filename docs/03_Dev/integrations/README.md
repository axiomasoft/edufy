# Требования Edufy к внешним пакетам

Документы фиксируют требования к будущему встраиванию пакетов по D10. Они не
подключают пакеты и не подтверждают готовность адаптеров. Billing, Files и Messenger
сохраняют текущую реализацию до проверки совместимости и отдельного переключения.
Существующее подключение AzGuard сохраняется.

**Актуализация 2026-10-30:** спроектирована следующая программа по
[ADR-008](../ADR/ADR-008_unified_ai_platform_integration.md).
Текущие local revisions, host pins, совместимость и blockers находятся в
[ecosystem-package-readiness.md](ecosystem-package-readiness.md).
AgenTools и SocKit имеют локальные репозитории; это не подтверждает готовность нового
Assistant Runtime или host adapters. Таблица ниже сохраняет исторический срез 2026-10-19;
её сведения об отсутствии Agent Tools заменены новой проверкой. Pins не изменены.

| Пакет | Статус на 2026-10-19 | Порт в Edufy | Требования |
| --- | --- | --- | --- |
| Billium | Checkout `d7b28ee55b5f`; контракты v1 draft, домен заявлен с P3; pin отсутствует | `Billing\Contracts\CreditLedger`, `Billing\Contracts\EntitlementPort`; внутренние `Billing\Application\Ports\LedgerEngine`, `Billing\Application\Ports\EntitlementEngine` планируются | [Billium](billium.requirements.md) |
| Vaulter | Checkout `0be50fd325d7`; core/media/drive/documents, collaboration опционально; pin отсутствует, соответствие профилю Files не доказано | Планируемый `Files\Application\Ports\FileCustody` | [Vaulter](vaulter.requirements.md) |
| chatom | Checkout `5cce7d0f8a55` новее pin `8d6b2ac050955ed91696c92b2d364c3a53629eb3`; адаптер недоступен | `Messenger\Contracts\MessengerPort` | [chatom](chatom.requirements.md) |
| AzGuard | Checkout `ec5391c3ed7f` новее pin `fb89b1b3b7c778f9156ceccb877b4896fff3d1e8`; подключён в identity/school/government | Grant sources владельцев, в том числе `Government\Authorization\MinistryGrantSource`; decision pipeline AzGuard | [AzGuard](azguard.requirements.md) |
| Tenant | Подходящего отдельного пакета нет; CoreX-кандидат `fad315ac4b3c` использует physical DB-per-account | `Edufy\Kernel\Tenancy\TenantContext`, `Edufy\Kernel\Tenancy\TenantKey`, `Edufy\Kernel\Tenancy\BelongsToTenant` | [Tenant](tenant.requirements.md) |
| Agent Tools | Отдельного пакета нет; CoreX-кандидат `fad315ac4b3c` зависит от CoreX Operations | Планируемый `AiCore\Application\Ports\AgentToolRuntime`; публичный `AiCore\Contracts\AgentRunner` сохраняется | [Agent Tools](agent-tools.requirements.md) |

Внешний пакет — implementation detail owning service. Его модели, исключения и
события не выходят в межсервисный API: владелец адаптирует их к контрактам Edufy.
Edufy не пишет в таблицы пакета; пакет не получает доступ к ORM других владельцев.
Публичные контракты и доменная политика остаются у сервиса-владельца.

Checkout revisions получены командой `git -C <path> rev-parse --short=12 HEAD`;
пути и результаты приведены в разделе «Статус» каждого документа. Pins прочитаны
из [private-packages.json](../../../architecture/manifests/private-packages.json)
и не изменены. Для chatom и AzGuard команда
`git -C <path> merge-base --is-ancestor <pin> HEAD` завершилась с exit 0:
закреплённый commit является предком локального HEAD. У tenancy и tools указан
общий HEAD репозитория CoreX, а не отдельная версия подпакета. README и
`composer.json` каждого checkout прочитаны; это сведения о заявленном профиле,
а не результат conformance-тестов.

Разделы Conformance задают будущие проверки: одинаковые сценарии и ожидаемые
результаты прогоняются против текущего адаптера и адаптера пакета. Переключение
допустимо после совпадения свойств; текущая недоступная реализация не считается
положительным эталоном готовности. В этом изменении наборы не реализованы и не
запускались. Если проверке нужна БД, используется только одноразовая `_test`-база
через docker compose tools с `TEST_RUN_ID`.

Общие ограничения интеграции: HTTP и другие внешние вызовы выполняются вне
DB-транзакций и SQL-lock; команды с записью идемпотентны по `operation_id`.
Timeout или потеря ответа означают `unknown` и требуют сверки состояния без
автоматического повтора эффекта. Политика денег, scope и авторизация остаются
обязательствами владельцев независимо от выбора пакета.
