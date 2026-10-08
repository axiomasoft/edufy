# Дополнительные исследования Perplexity и первичные источники

Дата: 2026-10-08. Пять обращений через `perplexity.search_advanced`, source `web`. Передавались описания архитектурных вопросов без исходников, credentials и пользовательских записей. Ответы помогают проверить механизмы, но не доказывают свойства репозитория и не выбирают за нас число сервисов.

## Обращения

| № | Вопрос | Сохранённый ответ | Как использован |
|---|---|---|---|
| 1 | Shared database, независимые релизы, PostgreSQL views/RLS/SET LOCAL | [shared-db](perplexity-shared-db.txt) | Shared-schema coupling и реальные privileges; исходная Government/core постановка теперь историческая |
| 2 | Durable per-consumer PostgreSQL delivery против RabbitMQ, leases/fencing/inbox | [delivery](perplexity-delivery.txt) | E1 для всей выбранной топологии, не только пилота Government |
| 3 | Prelaunch-проект: все границы сейчас, module vs deployment vs component tests, grants/contracts | [prelaunch](perplexity-prelaunch.txt) | Отдельный bootstrap/owned migrations/doubles/provider verification; granularity выбирается по обязанностям |
| 4 | Можно ли заменить атомарный clean-file approval receipts/saga; credit timeout uncertainty | [atomicity](perplexity-atomicity.txt) | Нельзя считать receipt доказательством current clean при commit; выбрана строгая Files-owned K2 |
| 5 | Контрпримеры для cached bootstrap, autoload, Identity, K1/K2, delivery, FK fixtures и 15 profiles | [adversarial](perplexity-adversarial.txt) | Проверка исходных предположений; результаты экспериментов и открытые поправки V1–V7 сохранены в [отчёте](../architecture-verification.md) |

Ответы 1 и 3 обрываются в середине последней темы. Из отсутствующей части выводы не делались; вопрос атомарности отдельно уточнён запросом 4. Запросы 3/4 сохранены целиком вместе с ответами. Первые два ответа сохранены после первоначального исследования. Рекомендации из старой постановки core/Government не являются действующим scope редакции 2.

Perplexity 3 рекомендует запрещать любые cross-context triggers/FKs. Как абсолютное правило это **не принято**: выбранный пользователем гибрид с одной БД позволяет K1/K2 для конкретных строгих invariants. Они не дают загрузку чужого модуля или произвольный доступ к данным. Perplexity 4 подтвердил различие между saga recovery и общей атомарностью; само решение сохранить строгую гарантию принято здесь на основании существующих business paths.

## Источники, открытые и проверенные отдельно

Для PostgreSQL используется версия 16 из Compose, Laravel — 13 из lock. Perplexity иногда ссылался на `/current/` PostgreSQL или Laravel 12; целевые ссылки ниже уточнены.

| Первичный источник | Проверенное положение | Применение |
|---|---|---|
| [Microsoft: границы микросервисов](https://learn.microsoft.com/en-us/azure/architecture/microservices/model/microservice-boundaries) | Границы выводятся из domain model/consistency/nonfunctional needs; chatty calls и совместные релизы требуют пересмотра | Группировка school/content/community/commerce — наше решение; 21 папка не означает 21 сервис |
| [Toby Clemson: testing microservices](https://martinfowler.com/articles/microservice-testing/fallback.html) | Component isolation заменяет внешних collaborators doubles; contract/E2E решают другие задачи | Module/service compositions и отдельная проверка интеграции |
| [Pact: consumer tests](https://docs.pact.io/consumer) | Consumer expectations проверяют реальный client interaction | Тестировать adapter, не вручную похожий запрос |
| [Pact: provider verification](https://docs.pact.io/provider) | Provider проверяется против ожиданий consumers с controlled states | Fake/schema сами по себе не дают совместимость; установка Pact не объявлена обязательной |
| [AWS: shared database](https://docs.aws.amazon.com/prescriptive-guidance/latest/modernization-data-persistence/shared-database.html) | Общая схема сохраняет development/runtime coupling | Раздельные релизы ограничены schema/API compatibility |
| [PostgreSQL 16: schemas](https://www.postgresql.org/docs/16/ddl-schemas.html) | Schema не жёсткая граница доступа; privileges/search_path имеют значение | Non-owner runtime roles и запрет чужих reads/joins/writes |
| [PostgreSQL 16: SELECT](https://www.postgresql.org/docs/16/sql-select.html) | SKIP LOCKED подходит queue-like claims, не consistent business snapshot; locking SELECT требует дополнительных прав | E1 и проблема старого Identity trigger |
| [PostgreSQL 16: CREATE VIEW](https://www.postgresql.org/docs/16/sql-createview.html) | Owner/invoker semantics влияют на base privileges/RLS | Не открывать чужие таблицы через случайный view bypass |
| [PostgreSQL 16: RLS](https://www.postgresql.org/docs/16/ddl-rowsecurity.html) | Owner/BYPASSRLS/superuser имеют особые режимы обхода | Реальные роли и негативные проверки; не полагаться на имя schema |
| [PostgreSQL 16: SET](https://www.postgresql.org/docs/16/sql-set.html) | SET LOCAL ограничен транзакцией, savepoint/rollback влияют на состояние | Контекст на правильной connection, cleanup worker |
| [PostgreSQL 16: explicit locking](https://www.postgresql.org/docs/16/explicit-locking.html) | Row locks удерживаются до конца транзакции; KEY SHARE не блокирует обычный non-key UPDATE | Сериализация K2 против persisted scan revoke и K1 против merge |
| [PostgreSQL 16: CREATE FUNCTION](https://www.postgresql.org/docs/16/sql-createfunction.html) | SECURITY DEFINER требует trusted search_path и ограничения EXECUTE | Узкие owner functions, запрет PUBLIC/default privilege holes |
| [AWS: transactional outbox](https://docs.aws.amazon.com/prescriptive-guidance/latest/cloud-design-patterns/transactional-outbox.html) | Atomic intent решает dual-write gap; consumer должен учитывать повторы | Own outbox + durable delivery + inbox/effect |
| [Microsoft: saga](https://learn.microsoft.com/en-us/azure/architecture/patterns/saga) | Несколько local transactions и компенсации не дают полной ACID isolation | AI/commerce reserve/capture/reconcile; не обещать глобальный rollback |
| [AWS: saga orchestration](https://docs.aws.amazon.com/prescriptive-guidance/latest/cloud-design-patterns/saga-orchestration.html) | Оркестрация требует явного состояния/компенсаций и обработки отказов | Durable workflows у владельца операции |
| [RabbitMQ: confirms/ACK](https://www.rabbitmq.com/docs/confirms) | Publisher confirm и consumer ACK подтверждают разные этапы | Брокер не заменяет inbox/business idempotency |
| [Laravel 13: queues](https://laravel.com/framework/docs/13.x/queues) | after_commit и worker retry/timeout не равны transactional outbox | Настоящий dispatch и согласованные leases/worker timeouts |
| [Laravel 13: deployment](https://laravel.com/framework/docs/13.x/deployment) | Cache и долгоживущие workers учитываются при релизе | Runtime/release cache isolation и restart/drain |
| [Laravel 13: container](https://laravel.com/framework/docs/13.x/container) | Concrete classes могут разрешаться без явной регистрации provider | Исключение provider само по себе не исключает чужую бизнес-реализацию |
| [Composer: autoload](https://getcomposer.org/doc/04-schema.md#autoload) | PSR-4, classmap и files определяют доступный для загрузки код | Состав autoload/dependencies должен соответствовать артефакту профиля |
| [RFC 7662: token introspection](https://www.rfc-editor.org/rfc/rfc7662.html) | Кеширование проверки допуска создаёт компромисс между производительностью и актуальностью отзыва | Явная семантика проверки Identity; это источник свойства, а не выбор OAuth-протокола для Edufy |

Число профилей, роли данных, отказ от обязательного RabbitMQ, K1/K2 и порядок A/B/C/D — решения для Edufy с учётом запроса владельца и просмотренного кода. Источники подтверждают свойства механизмов и их ограничения; корректность реализации установят перечисленные в плане проверки.
