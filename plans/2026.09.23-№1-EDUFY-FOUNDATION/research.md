# Основания общего плана

Дата проверки: 2026-09-23. Это выборочная проверка для планирования, а не новый
исчерпывающий аудит и не отчёт об успешном выполнении тестов.

Edufy: HEAD `a69607c`; в начале работы незакоммичены только три пользовательских аудита.
Agelto: HEAD `3acfd616`, checkout `agelto/agelto` внутри локального каталога проектов.
В Agelto есть посторонние незакоммиченные изменения; исследованы доступные файлы рабочего
дерева, они не изменялись. Ссылки Agelto ниже обозначают пути от корня его репозитория.
Положение checkout определяется через локальную топологию; не является частью deploy.

## Проверка аудитов по Edufy

Входы: [аудит 1](../../audits/2026-09-23-audit-1.md),
[аудит 2](../../audits/2026-09-23-audit-2.md),
[аудит 3](../../audits/2026-09-23-audit-3.md).

| Тезис/предложение | Проверенные источники | Вывод |
|:--|:--|:--|
| Три независимых аудита | SHA-256 файлов 1 и 2 совпадает: `13860dbca782307048136c4956a76bbf6c51c8f4e39f63c2f0cdd03e7548bce5` | Два разных текста; одинаковые выводы 1/2 не являются двумя подтверждениями |
| Большинство модулей без тестов | `tests/Feature`, `tests/Unit`, `tests/Arch`, `Modules/*/tests`, `phpunit.xml` | Найдены соответственно 296/8/31/21 файлов `*Test.php`; в Billing 29 feature-файлов, Timetable 9, Government 13. Нужна проверка discovery, содержания и запуска |
| Laravel-Modules как основа проекта | `composer.json`, ADR-004 | Принята папочная конвенция Composer/Laravel без vendor module-loader |
| 199 текущих ошибок PHPStan | `phpstan.neon`, `composer.lock`; анализатор не запускался | Число из аудита не подтверждено. Конфигурация `level: max` не подключает baseline; создавать его на основании старого отчёта нельзя |
| Crisis/InApp отсутствуют | `Modules/Notifications/src/Contracts/NotificationCategory.php`, `NotificationChannel.php`, `Domain/Detectors/CrisisFloorBreachDetector.php` | Cases существуют и импортируются детектором; тезис об отсутствии опровергнут. Исправность всей доставки этим не доказана |
| ClassGroup и SchoolClass — одно понятие | `Modules/SchoolOrg/src/Domain/Models/ClassGroup.php`, `SchoolClass.php` | Разные таблицы `org_class_groups` и `org_classes`; группа имеет nullable `class_id`. Автоматическое объединение ошибочно |
| Нужны новый root glossary и ownership registry | `docs/03_Dev/design/03_GLOSSARY.md`, `19_MODULE_MAP.md`, модульные `CONTEXT.md` | Глоссарий и JSON-реестр уже существуют; усилить полноту/синхронизацию, не размножать источники истины |
| Надо внедрить outbox/inbox | `Modules/Platform/src/Infrastructure/Outbox/{OutboxWriter,OutboxRelay,InboxDeduplicator,DeadLetterStore,DomainEventDeliveryJob}.php` | Механизм уже реализован. Следующая задача — проверить реальные границы и отказы, охват потребителей и операционное восстановление |
| Все проверки CI не блокируют | `.github/workflows/tests.yml` | `continue-on-error` стоит на PHPStan, Deptrac, Pint; тестовый шаг блокирующий. Нельзя распространять вывод на весь CI |
| Можно сразу запретить все чужие внутренности | `deptrac.yaml`, ADR-004, module map | Есть разрешения на целые модули и shared Platform-слои; сначала классифицировать реальные зависимости и перейти через совместимые контракты |
| Мок интерфейса доказывает контракт | Пример contract test в аудитах 1/2 | Он проверяет настроенный mock. Для гарантии нужны значимые примеры против реальной реализации и проверка её потребителей |
| Schema-per-tenant, снимки баланса, EXCLUDE, новая saga обязательны | Предложения аудитов, текущие доменные границы | Это варианты с отдельной ценой и условиями применимости. Нужны подтверждённые риски/измерения, согласованность с существующими инвариантами и reuse-проверка |

Структурные счётчики получены обходом `*Test.php`, без загрузки приложения. Это число
файлов, не число тестов, не test discovery и не процент покрытия требований.

## Конкретные ограничения и возможности Edufy

- [composer.lock](../../composer.lock): Laravel `v13.31.0`, Pest `v5.0.4`, PHPUnit
  `13.2.6`, ParaTest `v7.23.1`, PHPStan `2.2.13`. Docker использует PHP 8.5,
  CI содержит матрицу 8.4/8.5. Совместимость каждого job требует проверки в P0.
- [tests/Pest.php](../../tests/Pest.php) назначает Laravel TestCase и `Unit`-каталогу;
  есть TIA, pcov-restarter и shutdown-обработка предупреждений. Это кандидаты для
  измерения boot cost и проверки достоверности exit status, а не доказанные дефекты.
- [tests/TestCase.php](../../tests/TestCase.php) проверяет окончание имени БД `_test`
  и диск `testing`; [tests/bootstrap.php](../../tests/bootstrap.php) и штатные scripts
  фиксируют `edufy_test`. Laravel parallel DB names имеют суффикс процесса; готовность
  безопасного `--parallel` нельзя заявлять только по наличию ParaTest.
- [DatabaseSeeder](../../database/seeders/DatabaseSeeder.php) вызывает seeders уровней
  настроек, definitions, AI agents и школьных scopes, использует `WithoutModelEvents`.
  Полная цепочка страны/регионов/администратора/школы в этом entrypoint не представлена.
  Наличие отдельных других установочных путей должен проверить P0/P2.
- [TransferProcessTest](../../tests/Feature/Contingent/Transfer/TransferProcessTest.php)
  уже содержит двойное членство, третью школу, отмену, внешнего донора/приёмника,
  проверки актора и rollback. Начать с gap analysis его доказательств и соседних тестов.
- [DP-12 §2.3](../../docs/03_Dev/design/domains/DP-12_transitions-data.md) содержит
  конкретную матрицу судеб данных; [FSM-02](../../docs/03_Dev/design/processes/FSM-02_school-transfer.md)
  допускает несколько школ и переходный период. Общий инвариант «у ученика всегда
  только одна активная школа» нарушил бы требования Edufy.
- [DP-10 §2.3](../../docs/03_Dev/design/domains/DP-10_ministry-contour.md) описывает
  read-only контур чиновника. Создание школ от имени представителя государства требует
  отдельного определения актора и прав в целевом сценарии.
- [Test_Strategy](../../docs/03_Dev/Test_Strategy.md) содержит старый GitLab pipeline,
  процентные цели и более поздние контейнерные инструкции; фактический CI — GitHub Actions.
  [99_PROCESS_COVERAGE](../../docs/03_Dev/design/processes/99_PROCESS_COVERAGE.md)
  описывает проектирование FSM/данных/AC; статус «покрыт» не означает пройденный тест.
- [compose.prod.yaml](../../compose.prod.yaml) монтирует исходники, использует `latest`,
  отдельные `vendor`/frontend volumes и сборку фронта на запуске. [Dockerfile](../../docker/php/Dockerfile)
  предоставляет runtime, без отдельной immutable application-stage с кодом и зависимостями.
  Это проверенный разрыв с желаемой воспроизводимостью релиза, не утверждение об аварии.

## Agelto

Изучены инструкции, архитектура, конкретные классы и тесты, Dockerfile, production
Compose и установочные контракты. Полный аудит Agelto и исполнение его тестов не входили
в работу. Ниже отделены наблюдаемые механизмы от рекомендаций для Edufy.

| Механизм Agelto и путь | Польза для Edufy | Условие переноса |
|:--|:--|:--|
| `docs/dev/architecture.md`, `.ai/guidelines/glossary.md` | Одна доменная подобласть имеет последовательные имена во всех слоях; операции имеют понятный смысл | Применять внутри Edufy-модулей; словарь предметной области определить из ТЗ Edufy |
| `tests/Unit/Architecture/DomainLayoutTest.php` | Автоматическая проверка каталога, namespace и допустимых корневых классов | Ввести лишь необходимые правила принятой структуры и проверить, что намеренное нарушение действительно обнаруживается |
| `docs/dev/adr/0006-bounded-contexts-as-folders.md` | Явное обоснование отказа от массового namespace-ренейма по внешнему аудиту | Границу менять при смысловой/технической пользе; само существование текущей структуры не делает её неприкасаемой |
| `tests/Feature/Procurement/Pipeline/PipelineRecoveryFaultInjectionTest.php` | Повтор sweep, permanent failure, зависшие состояния, продолжение после сбоя | Аналогичные случаи применить к существующему outbox и бизнес-процессам Edufy; Queue fake дополнять delivery-проверкой |
| `tests/Support/Postgres/ConcurrentTransactions.php` | Реальные PHP/PG workers с readiness/stdin-барьером, без подбора sleep | Helper фиксирует `agelto_test`; для Edufy нужны изоляция запуска/процесса, таймауты, cleanup и проверка фактического подключения |
| `app/Services/Procurement/PipelineDispatcher.php` | Явная координация стадий, conditional claim, dispatch после commit | Извлекать принцип владения переходом; фактический класс использует Eloquent напрямую, поэтому описание «вся persistence только repositories» не следует принимать за проверенный факт |
| `docker/php/Dockerfile` | Stages runtime/development/frontend/dependencies/application/doctor; артефакты собираются в образ, есть revision/vendor labels | Адаптировать под расширения и приватные пакеты Edufy; OCR/LibreOffice и прочие зависимости Agelto не нужны автоматически |
| `docker-compose.prod.yml` | Один application tag для app/Horizon/scheduler; явные healthchecks, secrets, stop semantics | Выбрать роли и transport по Edufy; doctor-образ вводить лишь при необходимости диагностики |
| `docker/tests/prod-image-contract.sh` | Проверка build/run, состава образа, отсутствия source/vendor mounts и `latest` в production Compose | Поведенческие assertions и изолированный запуск дополнить статическими; grep-проверка одна не доказывает runtime-свойства |
| `docker/tests/clean-install-e2e.sh` | Изолированный Compose project, отдельные порты, pinned private vendor, чистая установка | Не переносить чужие пути/секреты/DB; испытать cleanup и одновременные запуски |

Agelto имеет четыре домена в плоском `app/**`, Edufy — 21 модуль. Сильная сторона
примера — конкретность правил и доказательств. Изученные файлы также имеют ограничения:
часть базовых image tags не закреплена digest, concurrency helper использует одну БД,
Unit подключён к Laravel TestCase, документация и реализация местами расходятся.
Поэтому оценка «отличная кодовая база» используется как повод изучить подходы,
но не как сертификат для копирования решений целиком.

## Внешние первоисточники

Perplexity использован для поиска механизмов и источников. Его первая выжимка
ссылалась на Laravel 12/Pest 4; после чтения lock проверка скорректирована на Laravel 13.
Обычный web-инструмент вернул ошибку соединения, сайт Laravel при прямом обращении —
403. Первичные тексты Laravel успешно прочитаны из официального GitHub-репозитория,
PostgreSQL — с официального сайта, Pest — из официального репозитория документации.
Ниже ссылки именно на проверенные источники; дата чтения — 2026-09-23.

| Источник | Подтверждённый механизм | Вывод для плана |
|:--|:--|:--|
| [Laravel 13 database testing](https://github.com/laravel/docs/blob/13.x/database-testing.md) | RefreshDatabase использует транзакции при готовой схеме; доступны отдельные стратегии полного reset и выборочные seeders | Разделить быстрые DB-проверки и случаи, которым нужен настоящий commit/reset |
| [Laravel 13 parallel testing](https://github.com/laravel/docs/blob/13.x/testing.md) | Отдельные БД с process token; lifecycle hooks для ресурсов | Сначала согласовать контракт изоляции Edufy; число процессов выбрать по измерениям |
| [Laravel 13 queues](https://github.com/laravel/docs/blob/13.x/queues.md) | Поведение after_commit и очередей относительно транзакции | Проверять постановку, commit и доставку на соответствующих границах |
| [Framework transaction manager на lock revision](https://github.com/laravel/framework/blob/7c75fbf93f91fa077d3df1c820cc14f4e59a9774/src/Illuminate/Foundation/Testing/DatabaseTransactionsManager.php) | Тестовый manager исключает оборачивающие test transactions при выборе callbacks и имеет специальное правило уровня 1 | Уточнение выжимки Perplexity: afterCommit в транзакционном тесте не обязательно подавлен; callback и реальный commit другому соединению — разные доказательства |
| [PostgreSQL 16: serialization failure handling](https://www.postgresql.org/docs/16/mvcc-serialization-failure-handling.html) | Повторять нужно всю транзакцию с логикой выбора SQL/значений; не всякий unique violation является временным | Реальные конкурентные тесты, ограниченные повторы, различение business conflict и transient failure |
| [Pest datasets](https://github.com/pestphp/docs/blob/master/datasets.md) | Именованные наборы и bound datasets после beforeEach | Выражать варианты одного бизнес-правила без копирования длинных сценариев; точный API сверять с установленной Pest 5 |

Проценты coverage, количество кейсов, budgets времени, порядок фаз и выбор пилота —
проектные предложения этого плана. Внешние источники не гарантируют конкретную
производительность Edufy и не заменяют тестовую проверку архитектурных решений.

## Границы выполненной проверки

Выполнены чтение исходников/документов, сравнение файлов аудита, подсчёт файлов тестов,
проверка lock/config и изучение первоисточников. Не выполнялись Composer/Pest/PHPStan/
Deptrac, Docker build/up, миграции, seeders и обращения к внешним бизнес-провайдерам.
Не измерялись покрытие, runtime, flakiness и состояние production.

P0 должен получить эти данные безопасными воспроизводимыми прогонами. Выборочная
проверка опровергает отдельные тезисы аудитов, но не доказывает отсутствие иных дефектов.

Практическая выжимка для следующих моделей: [карта продолжения](implementation-map.md).
Она связывает эти источники с фазами, командами и наблюдаемыми доказательствами.
