# Что сохранит перенос AgenTools на Rust

Срез локальных исходников на 13 декабря 2026 года. Пути ниже идут от корня указанного репозитория. Сверены отслеживаемые файлы и история Git. Отдельно воспроизведено расхождение хешей на синтетических данных. Полные прогоны, сетевые вызовы и миграции в эту работу не входят.

**Первым экспериментом стоит проверить воспроизведение уже принятого сообщения.** У Edufy одновременно есть две разные точки интеграции с AgenTools. В свежей версии пакета исчезла часть одной из них, а кодирование отдельных строк изменилось. Ускорение нового обработчика мало скажет о риске повторного вызова или потери истории.

## Три базы сравнения

| Контур | Что видно в коде | Что брать в проверку |
| --- | --- | --- |
| Edufy `85d2a0a9611d`, обычный сервис AI | В `architecture/manifests/private-packages.json` запись `agentools-platform` фиксирует `c35c2762ee69`. Локальный `.private/agentools-platform` на том же SHA. В `apps/ai/composer.json` и `modules/ai/AiCore/composer.json` два пакета через `dev-main`, в `apps/ai/composer.lock` у SDK указаны `spec_rev=2026-09` и L3. | Исходный профиль для компилятора, хешей и педагогических настроек. Сравнить `spec/revisions/2026-09/` и `fixtures/2026-09/` именно этого коммита с новыми правилами. Имя ветки и Composer path-reference не заменяют SHA из манифеста. |
| Edufy, отдельный профиль текстовой истории | Верхний раздел `tools/profiles/chatom-transcript/README.md` указывает пару Chatom `272b40183fad` и AgenTools `c22815ad5d12`. В `run.py` из того же каталога и `modules/community/Messenger/integrations/transcript/composer.json` видны отдельные зависимости и сборка. | Установку, включение и выдачу прав проверять по отдельности. Исторический результат этого профиля нельзя переносить на обычный Messenger или новые версии пакетов. |
| AgenTools `f76c1ae2f761`, текущий локальный main | `spec/v1/README.md`, `spec/platform/v1/README.md`, `SUPPORT.md`, `php/composer.json` устанавливают единственную текущую ревизию v1 без обещания миграции. SDK PHP и Dart, транспорт Dart MCP, платформа PHP. В `conformance/sdks.json` зарегистрированы PHP и Dart. `pyproject.toml` описывает проверочные скрипты. Rust-крейта в этом срезе нет. | Новый эталон для совместимости. Различать номер протокола, версию SDK, уровень тестирования, схему хранилища и версию конкретного адаптера. |

Сравнение `git diff c35c2762 f76c1ae2 -- packages/agentools-core/src` даёт только правки комментария и README. В `php/src` менялись 34 файла, включая сигнатуры подтверждений (`9b7b1b73`) и зависимость от часов при управлении арендой (`4f49aa47`). Одинаковая форма порта не гарантирует одинаковый результат вызова.

### Два разных моста к Chatom

1. **Chatom** поставляет `agentools/chatom` из `integrations/agentools-chatom`. В срезе `eb6141bc19f6` есть `src/Bridge/IncomingConsumer.php`, `OutgoingDelivery.php`, контракты видимости и аннулирования источника.
2. **AgenTools** в `c22815ad5d12:packages/agentools-chatom/` поставлял `agentools/platform-chatom`. В `src/NativeHistory.php` история читается с учётом зрителя, конкретной версии и хеша. `TextComposition.php` связывает приём, ограниченный шаг выполнения и восстановление. `TextResponsePublisher.php` готовит проверенный итоговый текст и ссылки до записи намерения доставить ответ. Данные этого примера относятся к текстовому пути.
3. **В актуальном AgenTools** коммит `99edb381` вывел `packages/agentools-chatom`, `extensions/chatom` и `extensions/loqum` из поставки. Пустой локальный каталог или оставшийся `vendor` может вводить в заблуждение. Проверка по `git ls-tree -r --name-only f76c1ae2 -- packages/agentools-chatom extensions/chatom extensions/loqum` не возвращает файлов. Новый checkout не удовлетворяет пути, который ожидает профиль Edufy.

Для консилиума остаётся выбор места для второго моста. Сравнить библиотеку рядом с Chatom, отдельное расширение AgenTools и реализацию на стороне хоста. В каждом варианте сохранить тесты старой пары, оговорить владельца релиза и проверить работу при отключённом расширении. Подключение только первого моста не воспроизводит второй.

### Реальные границы исполнения в Edufy

В `modules/ai/AiCore/src/` важны следующие привязки.

- `AiCoreServiceProvider.php:651–663` связывает `CanonicalJson` с `Infrastructure/AgenTools/SdkCanonicalJson.php`. Для `ReadContextCompiler` требуются обе текущие политики `ContextAccess` и `DeploymentAccess`. Без них возвращается `current_host_policy_not_configured`. Защищённые фрагменты проходят через `ContentPassageAccess` и `ContentPassageBlock` в той же папке адаптера.
- `Application/Profiles/SchoolOverlayComposer.php`, `PedagogicalProfileReleaseService.php` и `Contracts/Profiles/PedagogicalRuntimePinPort.php` используют типы и правила композиции платформы. Выдачу прав на релиз и закрепление версии для сессии проверять отдельно. Провайдер по умолчанию ставит заглушки для этих операций.
- В `AiCoreServiceProvider.php:630–650` для управляемого запуска, моста истории, пилотного текста и подтверждённого эффекта стоят `Unavailable…`. При этом строки 344 и 646 уже связывают `DatabaseLiveVoiceContinuity` и `ControLlmMultiDeploymentRouter`. Обобщение о недоступности голоса и маршрутизации в `docs/ai/application/integration-boundaries.md` отстаёт от этих привязок. Первый класс ведёт состояние реплик и ограничений на воспроизведение. Второй выбирает допустимое развёртывание из переданного списка. Эти привязки сами по себе не доказывают работу медиасервера или вызов модели.
- В `modules/community/Messenger/integrations/transcript/src/` отдельно живут `TranscriptHostAuthorization`, `SchoolTranscriptTenantMapping`, `TranscriptCommerceBudget`, `TranscriptOwnerVisibility`, `TranscriptSourceInvalidator` и `TranscriptCleanup`. Представления `school:<uuid>` и `school-<uuid>` относятся к разным контрактам. Проверять точное соответствие текущей школе, без глобального преобразования строк. Повторно проверять доступ при чтении, доставке и показе, включая уже сохранённые ссылки.

## Проверенное расхождение канонизации

Проверка из корня Edufy на PHP CLI 8.4.1 с двумя чистыми checkout. Использован реальный `SdkCanonicalJson` из Edufy и `CanonicalHasher` соответствующего комплекта. Домен `demo`, арендатор `school-demo`, значение `{"x":"…"}`. В строке между `a` и `b` по очереди передаётся сам символ Unicode.

| Ввод | SHA-256 платформы с c35c2762, префикс | С f76c1ae2, префикс |
| --- | --- | --- |
| `abc` | `3d20ff42ab21a092` | `3d20ff42ab21a092` |
| `a U+2028 b` без пробелов | `724bd057808df36e` | `146d46ed1d3daed4` |
| `a U+2029 b` без пробелов | `dee8bbe558872be2` | `38624cd2559d1b31` |

В `php/src/Schema/Canonicalizer.php` добавлен флаг `JSON_UNESCAPED_LINE_TERMINATORS`. Ранее в байтах результата было экранирование `\u2028`, теперь кодируется сам символ. В обеих версиях `packages/agentools-core/src/Common/CanonicalHasher.php` включает в хеш одно и то же обозначение `platform/v1`. При переезде опасно определять алгоритм только по этому обозначению. Влияние на уже сохранённые записи неизвестно.

<details>
<summary>Воспроизведение без загрузки Laravel и без записи в базу</summary>

```bash
for root in .private/agentools-platform ../packages/agentools; do
  git -C "$root" rev-parse --short=12 HEAD
  php -r '
    $root = $argv[1];
    require "$root/php/src/Schema/Canonicalizer.php";
    foreach (["CanonicalJson", "CanonicalHasher", "TenantId", "PayloadHash"] as $file) {
        require "$root/packages/agentools-core/src/Common/$file.php";
    }
    require "modules/ai/AiCore/src/Infrastructure/AgenTools/SdkCanonicalJson.php";
    $encoder = new AiCore\Infrastructure\AgenTools\SdkCanonicalJson(new AgenTools\Schema\Canonicalizer);
    $hasher = new AgenToolsPlatform\Core\Common\CanonicalHasher($encoder);
    $tenant = new AgenToolsPlatform\Core\Common\TenantId("school-demo");
    foreach (["abc", "a\u{2028}b", "a\u{2029}b"] as $x) {
        echo $hasher->hash($tenant, "demo", ["x"=>$x])->value, PHP_EOL;
    }
  ' "$root"
done
```

</details>

**Предлагаемая проверка перехода.** Сохранить исходные байты, результат и версию кодировщика в тестовом наборе. Воспроизвести старую запись старым алгоритмом и новый ввод новым. Если версия старой записи неизвестна, изолировать конфликт до сверки. Не подменять хеш задним числом и не создавать повторную операцию. Добавить дубли JSON-ключей, `{}`, `[]`, объект с ключом `"0"`, границы целых ±(2⁵³−1), порядок ключей Unicode и предельную глубину. Примеры в `fixtures/v1/golden/` и `php/tests/Schema/CanonicalizerOracleTest.php`.

## Что переносить и как сузить ядро

Это гипотезы для сравнения на одинаковых примерах. Основание — код AgenTools в `f76c1ae2f761`. В таблице `Core` означает `packages/agentools-core/src/`, `PG` означает `packages/agentools-postgres/`.

| Предмет | Исходная реализация | Предложение для проверки |
| --- | --- | --- |
| Сохранить семантику | `spec/v1/02_tool-contract-profile.md`, `03_action-lifecycle.md`, `04_confirmation.md`, `06_scenarios.md`, `09_idempotency-errors.md`, `12_hardening-semantics.md`. В `php/src/` это `Tool/ToolDescriptor`, `Scenario/ScenarioRunner`, `Confirmation/ConfirmationService`, `Idempotency/IdempotencyCoordinator`, `Contracts/EventStore`. | Дескриптор, проверяемое решение о действии, подтверждение привязанного запроса, повтор с тем же результатом, журнал. Проверять различия чтения, черновика и записи. Гарантию эффекта за пределами процесса даёт только участие владельца операции. |
| Сохранить идентичность | `Core/Common/IdentityKeys.php`, `RunCheckpoint.php`, `spec/platform/v1/alc-compatibility.json`. | Разделить входной ход, запуск, попытку модели, предложение, действие, эффект, доставку и версию учёта. Изменение тела под тем же ключом вызывает конфликт. Устаревший исполнитель и неизвестный исход не могут завершить работу. |
| Адаптировать для PHP и Rust | `Core/Security/HostAuthorization.php`, `Core/Context/ReadContextCompiler.php`, `Core/Profiles/Composition/`, `Core/Runtime/AdvanceRun.php`. | В чистом Rust-кандидате оставить типы, канонические значения, правила и детерминированные переходы. Проверить, нужен ли там компилятор контекста. В PHP сохранить удобные описания инструментов и границу хоста. Не копировать в два языка логику принятия решений без независимой проверки паритета. |
| Адаптировать хранение | `PG/schema/v1.sql` содержит 37 операторов `CREATE TABLE`. Есть дополнительные схемы в `PG/src/`. `Inbox/IntakeRepository`, `Outbox/Relay`, `Delivery/DeliveryRepository` и `Runtime/RunRepository` реализуют отдельные обязанности. | Простому боту нужны устойчивые идентичности, состояние и один источник истории. Отдельно посчитать цену подтверждаемых действий и восстановления после сбоя. Не считать все 37 таблиц обязательным минимумом. Проверить отказ при запросе функции, которую выбранное хранилище не обеспечивает. |
| Адаптировать поставщиков | `Core/Context/History/HistorySource.php` задаёт `recent`, `manifest`, `read`. `Core/Budget/BudgetPort.php` задаёт `admit`, `status`, `settle`, `release`, `renew`. В `packages/agentools-model-adapter/src/Anthropic/` есть HTTP-адаптер и обработка потока. | Сменные реализации истории, бюджета и модели. У Chatom остаются сообщения, у владельца расчётов остаются деньги. Неясный исход вызова требует сверки. Для минимальной установки сравнить локальный процесс и удалённый сервис при одинаковом поведении. |
| Проверить совместимость | PHP и Dart объявляют L3 в `php/composer.json` и `dart/agentools/pubspec.yaml`. `api/package-surface-v1.json` содержит 460 записей, из них 19 стабильных у PHP SDK и одна у Dart MCP. | Протокол поведения, публичные PHP-типы и API адаптеров проверять отдельно. Для Dart определить реальных потребителей до прекращения поддержки. Сохранить проверочный клиент на период перехода. |
| Вывести за границу ядра | `packages/agentools-laravel`, `packages/agentools-testing`, `extensions/{filament,knowledge,scheduler}`, исторические мосты Chatom и Loqum. | Раздельная установка по возможностям. Ученические профили, политика школы, CRM и учёт документов принадлежат хостам. В чистом ядре исключить обязательный фреймворк, базу, брокер, мультимедиа, модель и фоновые процессы. |

Для оценки компактности зафиксировать исходное состояние. На текущем SHA `git ls-files 'php/src/**.php'` даёт 155 PHP-файлов, в `packages/agentools-core/src` их 401. Это ориентир для инвентаризации, а не мера качества. По каждому варианту сравнить публичные типы, обязательные транзитивные зависимости, размер минимальной поставки, время холодного запуска и число внешних операций для одного чтения. Запускать одинаковые синтетические сценарии без сети, затем с локальными адаптерами. Время внешней модели измерять отдельно.

## Где уже есть смежная функциональность

| Локальный репозиторий | Проверяемая опора | Граница переиспользования |
| --- | --- | --- |
| ControLLM `14099b38361a`, ветка `codex/todo-completion` | `packages/core/composer.json` называет пакет `axiomasoft/controllm-core`, есть `packages/core/src/Application/Execution/RequestLedger.php`. Edufy в манифесте указывает `bce644ce2494` и в `apps/ai/composer.json` требует `axiomasoft/controllm` и `axiomasoft/controllm-contracts` версии 0.1.0. В локальном Git соседнего проекта этого объекта не найдено. | Сравнить контракты квот, маршрутизации, факта вызова и цены до выбора адаптера. Не добавлять второй источник списаний. Нужна воспроизводимая сборка версии Edufy. |
| KnowKit `adc97643fa18` | `packages/agentools-bridge/composer.json` описывает собственную привязку `platform-core` к `2054acda51eb`. Есть `packages/context-compilers/`, `packages/mcp-bridge/src/{Client,Server}` и `packages/chatom/`. | В матрице моста `upstream_seam=pending`. Локально зависимости моста не установлены. [Проверить доступ, версию и цитаты](../../EDUFY-TUTOR-LAB/KNOWKIT.md) в Edufy отдельно от подключения моста. |
| Vaulter AI `28c7ca4f3928` | `packages/agentools/composer.json` ожидает `agentools/sdk ^1.0`. В том же пакете `src/OfficeToolPort.php`, `src/AgenToolsOfficeExecutor.php`, `tests/ConfirmedWriteTest.php` и `tests/ParallelToolCallTest.php`. | Дополнительный потребитель для проверки чтения, черновика, подтверждаемой записи и возобновления. Номер зависимости Composer не доказывает совместимость с протоколом v1. |
| Botkit `59c701335f31`, локальная рабочая ветка | `packages/core/composer.json` требует Laravel 13 и `laravel/ai ^0.6`. Миграция `packages/core/database/migrations/2026_05_01_000000_create_bot_agents_table.php` содержит тип, родителя, область, определение, инструкции, инструменты и параметры. Для nullable-полей сама миграция отмечает особые условия уникальности. | Сравнить импорт декларации бота и PHP-фасад. Проверить конкурирующее создание глобального бота и конфликт наследования настроек. Не делать Laravel обязательным для Rust-хоста. |
| AgentHub `20d102a467ec` | `Cargo.toml`, `crates/agenthub-server/src/routes/mcp.rs`, `openai.rs`, `crates/agenthub-runners/`. Пакет оркестрирует CLI-задачи. | Проверить его как отдельный источник модельных ответов и пример Rust-маршрутов. Владение школьной историей, разрешением на действие или учётом ученика ему не передаётся. |

Это кандидаты для проверки по локальным исходникам. Наличие соседнего пакета не подтверждает его подключение к Edufy. Для Botkit выводы ограничены указанным коммитом, рабочая копия содержит посторонние изменения.

## Что должно доказать сравнение

**Версии среды.** `SUPPORT.md`, `README.md` и `.github/workflows/ci.yml` AgenTools указывают PHP 8.4/8.5, Dart 3.13.7 и PostgreSQL 18. README приводит Laravel 12, но `packages/agentools-laravel/composer.json` допускает 12 и 13. В Edufy `apps/ai/composer.json` требует PHP ~8.6.0 и Laravel ^13.8, `docker/compose.baseline.yaml` использует PostgreSQL 19. В отдельном `tools/profiles/chatom-transcript/run.py` по умолчанию PostgreSQL 17 и собственная фиксация Laravel 13.35.0. Сначала воспроизвести исходные среды, затем отдельно проверить целевую. Успешная установка Composer не доказывает прохождение всех сценариев.

**Наборы проверок.** `fixtures/v1/coverage.md` перечисляет 213 записей поведения, 93 проверки артефактов, 13 проверок самого стенда и 10 эталонных примеров. По этому отчёту векторами покрыты 403 из 413 проверяемых правил, включая 402 из 402 обязательных. У платформы отдельный `spec/platform/v1/fixture-cases.json` с 22 допустимыми и 18 отклоняемыми случаями. Покрытие правила примером ещё не означает его успешное исполнение.

- Для Rust подготовить адаптер к `spec/v1/11_conformance-harness.md` версии 1.1. `conformance/bin/run` передаёт сценарии внешнему процессу через JSON-строки и сам владеет ожиданиями. Сравнить состав идентификаторов случаев, результаты и коды отказов с PHP и Dart. Для неполного прототипа явно перечислить пропуски.
- Отдельно расширить чтение ревизии в `conformance/bin/lockstep::manifestRevision` и сравнение профилей в `conformance/bin/semantic-parity`. Сейчас они знают только PHP и Dart. Второй скрипт сравнивает экспортированные профили со `spec/v1/semantic-manifest.json` и между собой. Сравнение фактических результатов сценариев потребуется отдельно. Добавления строки в `conformance/sdks.json` недостаточно.
- Не смешивать это с MCP. В `spec/vendor/mcp/2026-07-28/PIN.md` закреплён снимок RC. В `conformance/mcp/README.md` зафиксированы 7 применимых из 32 обязательных клиентских сценариев и результат 7/7 для этого поднабора. Проверки проходят через `dart/agentools_mcp_dart/tool/conformance_client.dart`. Репозиторий не заявляет полной сертификации или покрытия сервера. Для нового адаптера заново выбрать редакцию протокола и совместимые клиенты, разделить роли клиента и сервера, перечислить неподдерживаемые возможности.

| Эксперимент после консилиума | Наблюдаемый критерий | Откуда взять исходные примеры |
| --- | --- | --- |
| Два одинаковых входа, изменённое тело, другой арендатор | Одна регистрация хода и запуска при повторе. Изменение тела под прежней идентичностью даёт конфликт. Области арендаторов разделены. | AgenTools `packages/agentools-postgres/tests/Runtime/IntakeTest.php`, `tests/Concurrency/ClaimsOutboxTest.php` того же пакета |
| Смена исполнителя между подтверждением и эффектом | Запоздалый результат не применяется. При неясном результате владелец сверяет сохранённый ключ операции. Повторной записи нет. | `php/tests/Idempotency/LeaseFenceTest.php`, `php/tests/Confirmation/ConfirmationProtocolTest.php`, `packages/agentools-postgres/tests/Effects/CrashTest.php` |
| Отзыв доступа после выбора контекста | Недоступный обязательный блок закрывает запуск. Отозванная ссылка не показывается при повторной доставке. | Edufy `modules/ai/AiCore/tests/Unit/AgenToolsContextTest.php`, `ContentPassageAccessTest.php`, отдельный профиль `TranscriptCandidateProfileTest` |
| Конфликт школьных настроек и новая версия бота | Нельзя ослабить обязательное ограничение, начатая сессия сохраняет исходную версию, текущие права проверяются снова. | Edufy `modules/ai/AiCore/tests/Unit/SchoolOverlayConflictTest.php`, `PedagogicalProfileReleaseTest.php`, `tests/Fixtures/agentools-no-dev.php` того же модуля |
| Потеря подтверждения доставки или расхождение учёта | Восстановление использует сохранённый ответ. Число вызовов модели и число денежных эффектов измеряются отдельно. Неопределённый результат остаётся на сверке. | AgenTools `packages/agentools-postgres/tests/Usage/recovery.php`, версия `c22815ad` пакета `packages/agentools-chatom` и Edufy `TranscriptCommerceBudget.php` |

Выход эксперимента — таблица версий, воспроизводимые входы, ожидаемые и фактические результаты, остальные расхождения и способ возврата к прежнему исполнителю для новых сессий. Пока уже начатая операция имеет неясный исход, смена исполнителя не должна превращать её в новый запрос.
