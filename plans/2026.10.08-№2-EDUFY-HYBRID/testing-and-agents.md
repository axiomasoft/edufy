# Изолированные тесты и работа над одним модулем

> **Ред. 4 / ADR-006:** уровни и смысл проверок ниже действуют; команды —
> `tools/bin/test module|service|contract` в контексте `apps/<service>`
> ([commands](grok/commands.md), [стандарт §11](../../docs/03_Dev/Service_Monorepo_Standard.md)).

Это целевой договор A4/A5/D1, не описание уже работающих команд. Основа — существующие P2.1 ресурсы и `make test-module`; они расширяются, а не заменяются вторым независимым runner.

## Уровни и смысл проверок

| Уровень | Что реально запускается | Что доказывает |
|---|---|---|
| Module unit | Код одного модуля и маленький kernel; без Laravel/DB, где они не нужны | Правила и ветвления владельца |
| Module application | Выбранный module provider/код, закрытый kernel и объявленные contract doubles; DB только там, где не подменяются необходимые local FK | Правила и ветвления модуля без чужих providers; не заменяет service PostgreSQL proof |
| Service component | Все модули одного профиля, его роль/схема, HTTP/worker boundary; внешние владельцы — doubles | Реальную композицию сервиса и локальные транзакции между его модулями |
| Consumer/provider contract | Настоящий outbound adapter потребителя; schema/examples; provider verification против настоящего handler владельца | Совместимость запросов, ответов, событий и ошибок для конкретных версий |
| PostgreSQL boundary | Несколько настоящих схем и ролей, раздельные connections | Grants, K1/K2, блокировки, гонки, rollback/outbox и запрет доступа |
| Selected integration / E2E | Явно выбранные настоящие сервисы, инфраструктура; внешние платежи/LLM/email в sandbox | Сквозной бизнес-результат и поведение при отказе |

Component isolation и contract verification дополняют друг друга. Источники: [Toby Clemson: component/contract tests](https://martinfowler.com/articles/microservice-testing/fallback.html), [Pact: consumer tests](https://docs.pact.io/consumer). Pact приведён как первичное описание метода, не как выбранная обязательная PHP-зависимость. В этом плане первоначально используются versioned schemas/fixtures и provider verification в существующем PHP test tooling.

## Что требуется от runner

Текущая команда `TEST_RUN_ID=<id> make test-module MODULE=Journal` не становится доказательством изоляции только из-за фильтра по имени теста. Целевые расширения её интерфейса реализуются в A4:

```sh
# Проектируемый интерфейс; сейчас наличие режимов не утверждается.
TEST_RUN_ID=journal_001 make test-module MODULE=Journal MODE=component
TEST_RUN_ID=school_001 make test-service SERVICE=school MODE=component
TEST_RUN_ID=gov_school_001 make test-contract CONTRACT=school-government
TEST_RUN_ID=pair_001 make test-integration SERVICES=school,government
```

A4 документирует окончательные команды в реальном Makefile/help и заменяет эти примеры, если они изменятся. Не создаёт wrapper, который внутри запускает полный `migrate:fresh` и все providers.

В отчёте каждого запуска: code revision/dirty-input digest, модуль/сервис, actual providers, migrations/schema list, роль и DB endpoint, fake/real adapters, версии contracts, discovery count, выполненные/пропущенные проверки. Нулевое число найденных тестов не даёт PASS. Health-only skeleton помечается как skeleton.

Разрешённые technical fixtures: локальные outbox/inbox/audit carriers и минимальный SQL contract double K1/K2, если они нужны тесту владельца. Запрещено создавать урезанную копию чужой бизнес-схемы и объявлять это интеграцией. SQL doubles проверяются отдельно на provider; отдельная PostgreSQL suite исполняет настоящие K1/K2. Поправка V3: PostgreSQL-проверки связанных данных используют всю необходимую настоящую схему owning service с включёнными local FK. Module unit/application проверки остаются изолированными; урезанные reference fixtures не заменяют доказательство настоящих инвариантов соседей внутри сервиса. Scope задания агенту по-прежнему ограничен его модулем; состав проверки указывается явно.

Каждый run получает отдельную DB/роль или доказанно изолированную schema, Redis prefix, queue namespace, cache/config paths, filesystem root, mail sink и worker identity. Preflight проверяет фактический DSN/role/path перед DDL/cleanup. Уничтожаются только ресурсы своего TEST_RUN_ID. Не использовать общую dev DB, не подменять HOME, не вызывать реальные платёжные/почтовые/AI системы.

Параллельные tests не разделяют advisory lock keys, scheduler leases, storage prefixes и cached bootstrap files. Проверяется запуск двух разных модулей одновременно и двух запусков одного модуля. Scoped тесты блокировок идут на PostgreSQL, не SQLite.

## Контрактные doubles

Producer владеет wire schema, error vocabulary, examples и provider state fixtures. Consumer владеет своим outbound adapter и expectations. Тест вызывает реальный adapter, включая serialization, auth context, timeout и idempotency headers, а не отдельно сконструированный похожий запрос.

Версия contracts фиксируется в task/release manifest. CI проверяет provider против expectations действующих consumers; несовместимое изменение не скрывается общей актуальной PHP-DTO из того же checkout. Для mixed-version проверки используются сохранённые артефакты предыдущей версии. Fake умеет reject/unavailable/timeout/duplicate/stale, не только success. Production config не допускает fake adapter; при недоступном реальном сервисе отдаётся определённая ошибка, а не тихая замена fake.

События проверяются producer serializer → wire schema → consumer decoder/handler. Порядок, задержка и повторы проверяются отдельно; schema validation не доказывает at-least-once или бизнес-корректность.

## Задание агенту

Минимальный task envelope:

```yaml
module: Journal
service: school
allowed_paths:
  - Modules/Journal/
  - tests/Feature/Journal/ # пока существующие tests не перенесены
contracts: [pinned-owner-contract-versions]
checks: [module-component, affected-provider-contracts, architecture]
resources: {test_run_id: journal_unique_run}
forbidden: [foreign-model-imports, foreign-table-writes, all-provider-bootstrap]
```

Пути примера уточняет реальный manifest: существующие tests живут и в корне, и в Modules. Агент читает паспорт владельца, contracts и свой срез; не обязан читать все 21 модуля. Нужное изменение соседа оформляется отдельной owner-задачей с конкретным contract delta. Затем владелец соседа выполняет её, а интегратор проверяет обе стороны. Это рабочий порядок, не требование запрашивать разрешение пользователя на каждый routine шаг.

Изменения общей композиции, мигратора, SQL capabilities и контрактного каталога имеют отдельного технического владельца. Агент бизнес-модуля не расширяет shared kernel/allowlist/grants ради прохождения своего теста. Новый foreign import или SQL-доступ останавливает архитектурная проверка.

Одна задача может быть выполнена одним агентом последовательно; обязательная группа параллельных агентов не вводится. Изоляция должна работать независимо от числа исполнителей.

## CI и завершение модульной задачи

- Изменение внутренних правил: scoped unit/component и архитектурная граница модуля.
- Изменение порта/schema: дополнительно consumer/provider checks всех затронутых связей.
- Изменение bootstrap/kernel/package: composition matrix всех затронутых профилей.
- Изменение DDL/SQL/grants: PostgreSQL boundary и clean-install проверки владельца/затронутых capabilities.
- Изменение денег, очередей, файлов, авторизации: соответствующие concurrency/crash/negative сценарии.
- Общий release: настоящая интеграция и dependency readiness; component GREEN её не заменяет.

Фильтр impact analysis строится из manifest модулей, процессов, контрактов и migrations. Неизвестная зависимость расширяет проверку и создаёт задачу атрибуции; не исключает тест молча. Старые suites переносить по поведению и владельцу, не механическим перемещением путей. Fixed coverage percent не заменяет доказательство критичных исходов.

D1 проводит репетицию: изменение Journal при выключенных Government/AI/commerce, затем изменение Government без school providers, затем изменение API обеих сторон. Должны быть воспроизводимы отдельный boot, module tests, отказ запрещённого SQL, contract incompatibility failure и зелёный результат после согласованного исправления. Доказательство — журнал этих запусков, а не наличие инструкции агенту.
