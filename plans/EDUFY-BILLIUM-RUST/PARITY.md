# Что именно меняется в Edufy

[Обзор](README.md) · [Проверки и переключение](MIGRATION.md)

Снимок исходников от 13.12.2026. Пути ниже даны от корня соответствующего репозитория. В таблицах `B/` означает `modules/commerce/Billing/` в Edufy, `M/` — `modules/commerce/Marketplace/`, `AI/` — `modules/ai/AiCore/`. Конфигурация показывает ожидаемую установку. Состояние рабочей БД, ключей, реальных платежей и подписанных актов при этой проверке не читалось.

## Три разных основания сравнения

| Что смотрели | Что установлено | Источник |
|---|---|---|
| Edufy `85d2a0a9611daa074ca727fa813b805c88113783` | `commerce` требует PHP `~8.6.0`, Laravel `^13.8` (в lock `v13.44.1`), `axiomasoft/billium-contracts` и `axiomasoft/billium-core` по `0.1.0`. Указан PHP-коммит `39cf0ef4ef564e80561c64ed8672a4d4ce89efd5` | `architecture/manifests/private-packages.json`, `apps/commerce/composer.json`, `apps/commerce/composer.lock`, `B/composer.json` |
| Конфигурация Edufy | Встроенная композиция `standalone-billium` в схеме `commerce`. Подключены platform, ledger, usage, rating, schedule, documents, collection, execution. Исходящие платежи по умолчанию выключены. Порог миграции и матрица RLS рассчитаны на 152 таблицы | `apps/commerce/config/{billium,edufy-billing-host}.php`, `B/database/migrations/2026_12_01_000100_install_billium_schema.php` |
| Эталон Rust | Снимок PHP `a3910f4407d253e0277cb75ee8fb3abe20a08654` в `contracts/reference/billium/manifest.json`. Проверка `check-contract-reference.py --upstream` разрешила все связи в 9 файлах с 5 идентификаторами схем. Это проверка содержимого снимка | Billium Rust `contracts/reference/billium/specs/modules.json`, `docs/release/parity.md` |
| Billium Rust `0b57c26a61f4f36cca8d3292b0a64d5429265f52` | Все 46 срезов отмечены PASS-1. Описаны дополнительные локальные проверки, внешняя квалификация и приёмка GA остаются открытыми. Сервис рассчитан на PostgreSQL 19. Пакет моста называется `billium/laravel`, PHP `>=8.4 <8.7`, Illuminate 13, sodium, канонизация JSON | `README.md`, `PROGRESS.md`, `TECH_DEBT.md`, `docs/release/local-hardening.md`, `bridges/billium-laravel/composer.json` |

**Ограничение местной сборки.** При проверке 13 декабря в `apps/commerce/composer.json` заданы пути к `.private/billium/packages/{contracts,core}`, а в этом checkout каталога `.private/billium` нет. В `apps/commerce/vendor/composer/installed.json` оба пакета отсутствуют. Исходный PHP-срез доступен через историю соседнего репозитория и указан ниже. До испытаний на стенде сверить манифест, оба пакета в Composer и фактическую ревизию. Совпадение номера спецификации само по себе этого не устанавливает.

### Один номер версии, два содержимых

У PHP на коммите Edufy в `packages/contracts/src/Contracts/SpecRevision.php` для `2027-01` указан `sha256:1795bcd7665d30de73b9591f42dd016f163f29e57a017072ad3829e4516fb8de`. У нового донора и в `crates/billium-api/src/application/mod.rs` указан `sha256:df22020ea1cd1761b84d9260ba733483ecce9bc6c6fa293f36b7fdf6b32e4147`. Нужны сравнение форм документов, доказательств, кодов ошибок и повторное чтение старых байтов обеими сторонами. Сохранить исходные байты, старое имя спецификации и хеш вместе. Запретить молчаливое переподписание или присвоение нового хеша старому документу.

В двух **PHP-каталогах** обнаружено 152 → 153 таблицы и 30 → 34 миграции. Для 30 совпадающих идентификаторов различаются все 30 контрольных сумм. У platform версия схемы выросла с 4 до 7, добавлены создание, заполнение и финализация `billium_opaque_receipt_lookup`. У documents выросла с 5 до 6, добавлена проверка закрывающих документов. Эти числа не задают число физических таблиц Rust. Нужна отдельная карта работающих данных, а изменение контрольной суммы требует анализа DDL и происхождения сборки.

Воспроизведение из корня Edufy при соседних локальных репозиториях, без установки пакетов или доступа к БД.

```sh
python3 ../packages/billium-rust/tools/bin/check-contract-reference.py --upstream ../packages/billium
python3 - <<'PY'
import json, pathlib, re, subprocess
def source(rev, path):
    return subprocess.check_output(['git', '-C', '../packages/billium', 'show', rev + ':' + path], text=True)
def inventory(catalog):
    modules = json.loads(catalog)['modules']
    return ({t for m in modules for t in m['ownedTables']},
            {i['id']: i['checksum'] for m in modules for i in m['migrationIdentities']})
old = '39cf0ef4ef564e80561c64ed8672a4d4ce89efd5'
reference = pathlib.Path('../packages/billium-rust/contracts/reference/billium')
new = json.loads((reference/'manifest.json').read_text())['commit']
a, x = inventory(source(old, 'packages/core/resources/modules.json'))
b, y = inventory((reference/'specs/modules.json').read_text())
print(len(a), len(b), sorted(a-b), sorted(b-a))
print(len(x), len(y), sum(x[k] != y[k] for k in x.keys() & y.keys()), sorted(y.keys()-x.keys()))
for rev in [old, new]:
    php = source(rev, 'packages/contracts/src/Contracts/SpecRevision.php')
    print(rev, re.search(r"'2027-01' => '([^']+)'", php).group(1))
PY
```

## Реестр интеграций и проверяемые разрывы

В первой колонке перечислены действующие точки вызова Edufy. В последней — будущие условия допуска. Упоминание серверного модуля не гарантирует наличия операции в установленном профиле, PHP-клиенте или договоре поддержки.

| Сценарий и доказательство в Edufy | Что есть на стороне Rust | Что подтвердить или добавить |
|---|---|---|
| Загрузка пакета. `apps/commerce/bootstrap/providers.php`, `tools/bin/new-service`, `B/src/BillingServiceProvider.php` | `bridges/billium-laravel/src/BilliumServiceProvider.php` регистрирует клиент и по флагу маршрут хоста `/billium/host-spi/v1` | В Edufy отключено автообнаружение. Менять источник генерации, манифест и Composer. Развести общий ключ конфигурации `billium` во время сравнения. Проверить работу при двух продавцах и смене школы внутри долгоживущего процесса |
| Допуск. `B/src/Infrastructure/Billium/Cutover/{CreditUnitCapabilityCheck,BilliumQualifiedMoneyAdapter}.php`, `B/src/Infrastructure/Tariffler/EdufyQualifiedBillingRoute.php` используют RLS, SQL, цены, реестр событий, права сессии | `crates/billium-api/src/application/mod.rs` начинает с platform и ledger, пустых каталогов и supportedUnits. `adapters/surface.rs` добавляет схемы, признаки исполнения и доступность входа usage. Код `crates/billium-server/src/application/mod.rs` вычисляет состав отдельно | Прямой подстановки этого ответа в старое условие восьми модулей недостаточно. Расширить договор проверки состава, версии, валюты, единиц, правил цены и каталога. Подтвердить разрешённые вызовы тестами. Запрещено подменять отсутствие функции фиктивным ответом |
| Выдача документов, долг, аллокации. `B/src/Infrastructure/Contracts/BilliumPaymentAdapter.php` создаёт обязательства по строкам, счёт, документы, намерение, запускает исполнение | Rust `crates/billium-api/src/adapters/host/{receivables,commercial,spi}.rs`, `adapters/documents.rs`. У `bridges/billium-laravel/src/LedgerClient.php` пять операций помимо конструктора. Это `observe`, `paymentStatus`, `findReceipt`, `issueInvoiceDocument`, `readLegalDocument` | Зафиксировать недостающие типизированные команды и чтения. `findReceipt` разбирает квитанцию аллокации, универсальный поиск исхода по ключу каждой команды нужно доказать отдельно. Внешний запрос выполнять вне локальной транзакции. Для связанных изменений на стороне Rust требовать атомарную команду либо явное состояние продолжения |
| Витрина, покупка пакета и возврат. `M/src/Infrastructure/Commerz/Gateways/Billium{Payment,B2bInvoice}Gateway.php`, `Outbox/BilliumPaymentOutcomeToCommerzBridge.php` | Команды исполнения и разнесения платежей. Возврат в репетиции сохраняет исходную привязку провайдера | Хранить неизменные доли заказов группы, налоги, доставку и соответствие продавцов. При возврате проверить блокировку права Tariffler и лимит доли. Одна подтверждённая покупка даёт одно исполнение заказа. Неразрешённый исход не даёт нового платежа |
| Платёжный шлюз, банковская выписка и касса. `B/src/Presentation/Http/PaymentWebhookController.php`, `B/src/Infrastructure/Billium/{Payments,Fiscal}/` | `docs/operations/server.md` и `crates/billium-server/src/lib.rs` описывают профили. Для исходящих платежей нужен `remote-billium` со сборкой `remote` и подключённым payment SPI. В этом профиле исключён приём внешних payment observations. Есть отдельные `execution-commands` и код `crates/billium-api/src/adapters/fiscal.rs` | Сопоставить YooKassa, банковские подтверждения, АТОЛ и получателей поздних callbacks с реально смонтированными маршрутами. Различать вход наблюдения платежа и обработку callback исполнения. Подтвердить сохранение исходного сообщения, поиск без повторной отправки и ручное вмешательство. Не добавлять автоматический возврат банковского перевода без подтверждённой поддержки |
| Отображение документов и сверка. `B/src/Presentation/Internal/{DocumentListHandlers,PaymentReconcileHandlers}.php`, `B/src/Infrastructure/Billium/Documents/DocumentRenderBindingStore.php` читают `billium_*` совместно с `bil_*` | Прямое чтение одного документа в мосте и интерфейсы рендеринга не покрывают выборки Edufy | Ввести запросы по области или версионированное локальное представление. Сохранить фильтры, старый числовой курсор, правила видимости и однозначную проверку выписки. `PaymentReconcileHandlers` уже работает внутри транзакции Wire. Нужен проверенный до транзакции снимок с контролем актуальности либо проекция с позицией журнала. При отставании исключить ложный успех |
| Налоги, PDF, ЭДО, хранение. `B/src/Infrastructure/Billium/{Tax,Documents}/`, `contracts/files/http/v1/operations.json` | `bridges/billium-laravel/src/Host/{Endpoint,Driver}.php`, `crates/billium-server/src/adapters/host_spi/documents.rs` | Передать в драйверы снимки строк, налогов и профиля. Проверить номер, детерминированный PDF, контрольную сумму, отдельные версии, хранение через `files.documents.*`, размещение крупных файлов, удержание удаления и истечение доступа. Статус доставки и архив подписи проверять раздельно |
| Квоты, согласия, периоды. `B/src/Infrastructure/Billium/Relay/`, `B/database/seeders/BilliumUsageAndRatingSeeder.php`, `B/src/Presentation/Internal/OverageConsentHandlers.php` | `crates/billium-usage/src/application/mod.rs` принимает единицу `credit` в домене. Команды `adapters/host/commercial.rs` касаются цены, расчёта и расписания | Отдельно доказать по HTTP регистрацию метрик, приём `usage.fact.v2`, полноту источника, исправления, заморозку агрегата, повторное чтение и выпуск обязательства. Проверить все четыре метрики Edufy, включая `active_seats`, `tutor_consultation_sec` и `storage_gb_month`. Наличие метрики не доказывает поток данных |
| События и доставка. `B/src/Infrastructure/Billium/Runtime/EdufyBilliumEventPublisher.php`, `B/src/BillingServiceProvider.php` | В Rust есть outbox и отдельный экспорт учётных фактов. Потребитель FinBridge квалифицируется отдельно в `docs/release/consumer-qualification.md` | Сохранить пять маршрутов `invoice.issued`, `credit_note.issued`, `payment.outcome`, `allocation.applied`, `discrepancy.recorded` с версией v1 и преобразованием в `billing.*`. Среди пяти имён только для `billing.invoice.issued` найдены отдельная схема в `contracts/commerce/events/` и запись в `B/resources/events-registry.json`. Для остальных четырёх выяснить назначение до публикации за границы сервиса. Через входной журнал с дедупликацией записывать в `carrier_outbox` в одной локальной транзакции. Учётные факты не заменяют эти события |

### Особенность области данных

Сервер создаёт один `TenantScope` по tenant, installation, seller, environment в `crates/billium-server/src/lib.rs`. Клиент Laravel регистрируется как singleton с заданным seller. В Edufy у платформы, школы и министерства разные привязки в `B/src/Infrastructure/Billium/Runtime/EdufyCallerContext.php`. На консилиуме сравнить раздельные экземпляры на область и расширение серверного маршрутизатора с подтверждаемой привязкой области к полномочиям. Оценить число подключений PostgreSQL и эксплуатационные расходы в обоих вариантах. Для первого опыта достаточно одной изолированной установки. В тесте на два продавца одинаковый внешний ключ у разных школ не даёт чтения чужого результата.

Для контейнеров проверить адреса и взаимодействие PHP ↔ Rust. В `bridges/billium-laravel/src/Wire/SignedTransport.php` незашифрованный HTTP разрешён только на loopback, время соединения ограничено двумя секундами, весь запрос тремя. Для разных контейнеров предусмотреть HTTPS и измерить вложенное ожидание подписанного вызова драйвера. При исчерпании пула PHP или потере ответа действует протокол сверки.

## Платный учебный диалог

1. **Допуск.** `AI/src/Application/Run/ReserveRunIntent.php` фиксирует намерение. `contracts/commerce/http/v1/operations.json` содержит пять прежних операций резервов и девять операций нового протокола, включая `budget_preview` и `authorize_dispatch`. В `AI/src/Infrastructure/ControLLM/EdufyTarifflerQuotaDebitAdapter.php` один файл содержит и адаптер Wire, и `RunLeaseReservations`. Протокол уже начатой операции сохраняется при смене сервера Billium.
2. **Расчёт и доступ.** `AI/src/Application/Run/{SettleRunExecution,RunIntentBinding,RunPaymentGuard}.php` связывают намерение, задание, резерв, расчёт и выдачу платного ответа. Неопределённый результат требует сверки. Поздний ответ или истечение аренды сами по себе не разрешают повторный вызов, выдачу или освобождение средств. Для голоса `AI/src/Infrastructure/Voice/Drivers/LoqumVoiceSessionDriver.php` использует проверенную квитанцию и путь поздней сверки. Вариант консервативного списания в v2 не доказывает наличие учебного результата.
3. **Себестоимость.** `AI/src/AiCoreServiceProvider.php` и `AI/src/Infrastructure/ControLLM/ControLlmMonetaryCostReader.php` читают подтверждённую стоимость провайдера и валюту из записей ControLLM. При отсутствии данных возвращается `unknown`. Это отдельная величина наряду с кредитами школы и её денежным счётом.
4. **Перерасход.** В `B/src/Infrastructure/Billium/Relay/` обработчик `SourceWindowCloseConsumer` принимает подписанное `ai.usage.window_closed`. `WindowPublisher` проверяет полноту и порядок, `BillableRelay` пересылает разрешённые строки Tariffler. `DeliveryStore` продвигает курсор после совпадения результата, идентичности и дайджеста. Исправление содержит номер и дайджест предыдущей версии. `PeriodBilling` сравнивает агрегат с последними версиями строк в границах манифеста, выпускает документы либо фиксирует нулевой расчёт. Владелец тарифицируемого события определён один раз.
5. **Пример для теста.** Синтетическая строка из 12 345 минимальных единиц даёт `1.2345 credit`. В цене `ai_credits_overage` второй пересчёт делит количество кредитов на размер ценового блока 10 000, получаем `0.00012345` блока. RUB имеет две дробные позиции. При условной цене 10 000 RUB за блок и нулевом налоге ожидается 123 копейки после округления. Проверить отдельные примеры на половине копейки и с налогом по сохранённому правилу. Исправление той же строки на 10 000 единиц заменяет её вклад на `1.0000`, закрытый период требует связанной корректировки. Источник масштаба и округления — `B/database/seeders/BilliumUsageAndRatingSeeder.php`.

Проверить также потребителей `modules/school/Analytics/src/Application/Usage/ReadSchoolAiUsageSummary.php` и `modules/notifications/Notifications/src/Application/Routing/ResolveBillingAlertRecipients.php`. Для аналитики сохранить различие нулевого расхода и неизвестной стоимости, для уведомлений — адресата по продавцу и счёту.
