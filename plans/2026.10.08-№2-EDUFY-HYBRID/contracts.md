# Контракты целевой гибридной архитектуры

Детализация исполнения от 2026-10-09: [Grok iterations](grok/README.md) и
[конкретный wire protocol](grok/wire.md). Это target; текущая реализация отмечена
отдельно в status.json. V1–V7 сохраняют приоритет над ранними предположениями.

Редакция 2; все решения здесь — target, не утверждения о текущем runtime. Состав: [boundaries](boundaries.md). Изолированные проверки: [testing-and-agents](testing-and-agents.md).

Исполнительные поправки A от 2026-10-08:
V1/V2/V3 из `architecture-verification.md` имеют приоритет; конкретная
декомпозиция и приёмка — `execution/A-detail.md`. Остальные V4–V7 сохраняют
owner slices и требуют настоящих business/DB/load доказательств B/C/D.

## R1. Композиция и код

> **Заменено ADR-006 (редакция 4).** Сервис — отдельное приложение
> `apps/<service>` с собственным `composer.json`/lock, `service.json` и
> образом; модули — пакеты `modules/<service>/<Module>`; chassis — `packages/*`;
> схемы — `contracts/<owner>/`. Роль процесса — команда контейнера; `APP_RUNTIME`,
> receipts и компилятор замыкания не используются. Ниже остаются в силе только
> правила о Contracts внутри сервиса, wire DTO без ORM/closures/PHP-классов,
> подписках consumer/схемах producer и закрытом kernel. Текст прежней редакции:

Один Laravel root; `APP_RUNTIME` — один из 15 профилей, `APP_PROCESS` — http/worker/scheduler/console и realtime только для заявленного профиля. Composition manifest перечисляет local providers/routes/commands/handlers/policies, внешние adapters, разрешённые package providers, migration paths и capabilities. Это закрытый список; неизвестные значения дают ошибку до обслуживания запросов. Глобальный fallback «загрузить всё» запрещён.

Модуль вызывает соседний модуль через Contracts; внутри сервиса возможен local adapter. Между сервисами production adapter всегда сетевой/событийный, кроме K1/K2 и технического SQL transport. Загружать чужой бизнес-provider для PHP-интерфейса нельзя. Wire DTO/schema не содержит Eloquent, closures, PHP class names объектов/handlers или сериализованные jobs другого домена.

Подписки потребителя объявляет consumer, schemas — producer. Сборка проверяет их совместимость, не делает `class_exists` чужого handler в каждом runtime. Morph map, FSM, настройки, erasure/retention registrations и scheduled commands также выбираются по owner manifest. Импорты, dynamic DI, FQN, raw SQL, trigger/function bodies и package auto-discovery входят в проверку границ.

Kernel — закрытый список из [boundaries](boundaries.md). Изменение kernel запускает composition matrix всех потребителей; shared source из одного checkout не заменяет проверку совместимости разных релизов.

Общая build основа выпускает отдельные конечные artifacts с owner code,
разрешённым kernel/contracts/package closure; foreign executable code
отсутствует в final filesystem и доступных final слоях. Composition guard
не является sandbox. Runtime/process/revision/composition и dependency
provenance кеша проверяются до исполнения cached PHP; config/routes/events/
services/packages cache paths разделены. Composer discovery hooks имеют
явный build/tooling composition context и не обходят manifest.

## R2. Общая PostgreSQL и схемы

Одна PostgreSQL 16, service schemas, таблицы каждого модуля назначены поимённо. Runtime LOGIN не является schema/table owner, superuser или BYPASSRLS; не имеет членства migrator/owner/соседних ролей, CREATE в общих schemas и чужих DML/SELECT. HTTP и worker могут иметь разные роли с меньшими правами. Мигратор — отдельный deployment job; приложения автоматически DDL не выполняют.

Новые таблицы/sequence/functions получают корректные default privileges от фактического создающего owner; существующие grants проверяются отдельно. Кеш, sessions, jobs/failed_jobs, scheduler locks, package tables тоже имеют владельца. Общая env-переменная с bootstrap PostgreSQL user не используется как runtime credential.

Schema сама по себе не изолирует данные: это обеспечивают privileges. [PostgreSQL 16: schemas](https://www.postgresql.org/docs/16/ddl-schemas.html). Прямые cross-service joins запрещены отсутствием SELECT. Чтение разрешённых сведений идёт через API/events и локальную проекцию; широкие cross-schema views не вводятся как обход.

RLS используется адресно для scoped carriers, если нужна строковая граница; наличие `SET LOCAL` не считается удостоверением вызывающего. Service identity определяется реальной DB-role/service credentials, actor/scope проверяется владельцем. Runtime не владеет таблицей; покрываются owner/BYPASSRLS обходы, connection reuse и savepoints. Tenant-контекст очищается в `finally` и не протекает между worker jobs.

Для незапущенного продукта A3 может собрать новую чистую схему/упорядоченные owner migrations без многомесячного dual-write. Существующие незакоммиченные изменения и локальные данные не удаляются автоматически. Fresh install/сверка выполняются на одноразовой БД; перенос нужных dev fixtures — адресная задача. После первого выпуска схемы эволюционируют expand–migrate–contract с окнами совместимости.

Partition/trigger DDL maintenance выполняется отдельным owner-controlled
job с maintenance credential. Обычные console/worker/scheduler роли не
получают DDL; вне-транзакционные DETACH CONCURRENTLY/FINALIZE не маскируются
SQL functions. Recovery/revalidation maintenance сохраняет durable state.

## T1. Модульные и PostgreSQL доказательства (V3)

Unit/application composition одного модуля загружает его код, closed kernel
и объявленные doubles. PostgreSQL-проверки связанных local данных запускают
всю необходимую настоящую schema owning service с включёнными FK. Задание
агенту остаётся ограниченным модулем; состав relational проверки указывается
явно. Reference fixtures не заменяют реальные FK/invariants соседей внутри
сервиса и не получают integration GREEN. Contract/integration/DB boundary
проверки имеют отдельные resources и actual traces. Нулевой discovery и
skipped-only suite не являются PASS.

## R3. Аутентификация и авторизация

Identity владеет credentials, login/recovery, sessions и canonical account. Целевой вход — центральный Identity login и одноразовый audience-bound обмен для приложения; session/refresh остаются в Identity. Runtime получает Principal DTO, а не `Identity\Domain\Models\User`. Библиотеки AzGuard/Chatom получают локальные adapters над DTO, не требуют импорта всех domains.

Для защищённых операций Identity online validation проверяет актуальность сессии/блокировки/canonical identity; недоступность означает unavailable/deny, не доверие бесконечному cached token. Короткие подписанные credentials применяются только с явно определённой audience/expiry; длительная offline-авторизация не входит в начальную схему. Transport service identity и пользовательские полномочия различаются; заголовок actor_id от неизвестного клиента не доверенный principal.

Каждый владелец проверяет текущие memberships и полномочия своего объекта: school, ministry, club. Identity не является владельцем всех продуктовых ролей. Government проверяет свою актуальную юрисдикцию локально и повторяет проверку перед выдачей долгого export. Публичные/read-model данные не служат основанием административных прав. Revocation применяется к новой защищённой операции после фиксации у её владельца; уже переданные байты обратно не отзываются.

Scope типизирован: school/ministry/club/person/platform с owner/id и purpose. `school_id` сохраняет школьный смысл; NULL — не системные полномочия. School guards не отключаются для B2C; используется другой явный scope. Academic consent/visibility решает school; clubs/learning — собственные владельцы. Общая личность или родство не означает автоматического доступа ко всем образовательным данным.

## K1. Каноническая ссылка Identity — осознанное SQL-исключение

Существующий canonical-account trigger блокирует запись на merged account, но использует `SELECT ... FOR SHARE` с правами caller. При ограниченных ролях он сломается без дополнительной capability; выдавать сервисам UPDATE users ради trigger нельзя.

В целевой архитектуре Identity владеет узким versioned SQL guard канонической ссылки. Guard исполняется на connection/transaction доменного владельца, проверяет и блокирует authoritative account row против concurrent merge. Caller не читает персональные колонки и не меняет users. Identity merge работает с теми же guard rows и согласованным порядком locks. K1 относится к новым ссылкам и гонке merge, не подменяет online auth/membership.

Миграции регистрации trigger/вызова guard принадлежат модулям ссылок; сама функция и её signature — Identity. Не все существующие account FKs надо механически сохранять: A1 разделяет историческую ссылку, canonical new reference и auth. Должны быть доказаны те же бизнес-исходы merge race из FOUNDATION P5.9, включая связи в сессиях.

## K2. Files — отдельный сервис с атомарным binding capability

Upload, storage, scan, prepare attachment и download обслуживает только Files. Байты версии неизменяемы; receipt содержит file/version/hash, scan revision, owner object/service, operation ID и actor binding. Объектные права устанавливает владелец через явный контракт, не callback в Files с чужой ORM. Непроверенный/истёкший/чужой файл не выдаётся.

Для существующих строгих approval/publication транзакций используется Files-owned SQL capability, например `files.commit_binding_v1(prepared_operation_id, expected_revision)`. Это проектируемая сигнатура, не существующий метод. Prepare выполняется Files до транзакции вызывающего; оно проверяет upload/actor и сохраняет bounded набор файлов и назначение. В короткой доменной транзакции K2:

1. Проверяет реальную роль caller, назначение/object, одноразовый operation ID, срок и ожидаемые версии; произвольный список чужих файлов передать нельзя.
2. В фиксированном порядке блокирует authoritative file/scan/binding rows, перепроверяет clean/expiry и запрет rebind.
3. Фиксирует только разрешённую binding-операцию Files. Вместе с доменным approval, audit/outbox commit или rollback происходит на одной PostgreSQL connection.

Все пути изменения verdict/revoke/delete Files конфликтуют с теми же locks. Проверки с `FOR KEY SHARE` недостаточно для изменений неключевого verdict. После commit более поздний revoke запрещает новую выдачу файла в Files и посылает событие владельцу для приостановки зависимой функции. Эта гарантия относится к записанному scan verdict, не к неизвестному результату будущего анализа. [PostgreSQL 16: row locks](https://www.postgresql.org/docs/16/explicit-locking.html).

Receipt + асинхронный revoke **не гарантируют clean в момент approval commit**. Поэтому строгий контракт не заменяется такой схемой без изменения требования. K2 — выбранная постоянная граница гибрида с общей БД, не совместно загружаемый Files provider и не временный доступ ко всем его таблицам. Сетевые вызовы/сканирование внутри этой транзакции запрещены.

Role-bound функции проверяют первоначальный разрешённый LOGIN (`session_user` при выбранной схеме отдельных подключений); `current_user` внутри SECURITY DEFINER является владельцем функции и не доказывает личность caller. Pooler не смешивает service logins; SET ROLE/membership escalation отдельно запрещены и проверяются.

K1/K2 имеют отдельных владельцев функций с минимальными privileges, fixed trusted search_path, schema-qualified identifiers, проверку caller-role и отзыв PUBLIC EXECUTE в той же DDL-транзакции. Owner функции не универсальный migrator. Проверяются подмена temp objects, role membership, forged operation, повтор, deadlock/retry и rollback. [PostgreSQL 16: безопасные SECURITY DEFINER functions](https://www.postgresql.org/docs/16/sql-createfunction.html).

Это два бизнес-исключения из сетевых границ. Технические append/claim/ack функции транспорта перечисляются отдельно. Новое исключение требует конкретного бизнес-инварианта и изменения контракта с тестами; нельзя добавлять его просто ради сохранения старой реализации.

## G1. Юрисдикция и государственные данные

Government — единственный источник current jurisdiction/history. Смена ведомства одной локальной транзакцией меняет историю/текущую запись, audit и outbox. School получает версионированную копию для отображения/аналитики; задержка этой копии не сохраняет старому ведомству право чтения. `org_schools.ministry_id` не является authority и не меняется Government SQL-кодом.

Существующий INV-83 разделяется: неизменяемое требование — единственная корректная история и немедленная проверка доступа по authority; прежняя history+school-denorm atomicity заменяется eventual projection с revision/tombstone/rebuild. Тесты истории сохраняются, тест общей транзакции переписывается вместе с каноном, а не молча удаляется. SQL seam J1 прежней редакции исключён.

School владеет выпуском агрегатов для Government, включая suppression до передачи. Payload: source ID/version, school, период, form version, source_as_of/computed_at, completeness и revision. Government не выбирает персональные школьные строки для собственного пересчёта. Уже имеющиеся Gov read models/exporters переиспользуются.

Backfill: generation ID, checkpoint/high-water mark, catch-up событий после него, итоговая сверка; переключается только законченная generation. Раннее событие новой generation не смешивается со старой. Историю, которой нет в источнике, не восстанавливают предположением; результат incomplete, экспорт нужной формы блокируется с причиной. Текущие полномочия проверяются отдельно от дат агрегата.

Countries/regions/territories публикует Government; school onboarding получает narrow reference API/cache с явной версией. Отказ Government не заставляет school загрузить его provider. Операция, которой нужен authoritative reference, возвращает unavailable.

## E1. Надёжная доставка

Транспорт программы — PostgreSQL. У каждого владельца собственные transactional outbox/inbox и локальный audit carrier. Outbox записывается той же connection, что бизнес-изменение. В `integration` лежат versioned transport catalog и per-consumer deliveries; доступ через узкие role-bound append/claim/ack APIs, не общий DML всей платформы.

Relay публикует outbox в transport и помечает локальное состояние идемпотентно; уникальные `(producer,event_id)` и `(event_id,consumer_key)` исключают повторное создание доставки после crash. Catalog version и required recipient set фиксируются при публикации. Новый subscriber не становится задним числом обязательным для всех старых событий; ему нужен явный backfill. Удаление subscriber требует drain/retirement policy, не исчезновения класса из текущего binary.

Каждая delivery имеет собственные state, attempts, available_at, lease token/expiry и last error. Один consumer не расходует retry другого. Единственный retry owner — delivery protocol; queue worker не ведёт конкурирующий бесконечный retry. Unknown version уходит в recoverable quarantine/DLQ с сохранением payload и диагностикой, а не ACK/drop.

Consumer в короткой DB-транзакции блокирует delivery и проверяет актуальный lease/fence **до эффекта**, вставляет unique inbox, меняет собственные данные и подтверждает обработку. Reclaim не обходит удерживаемую блокировку. Проверка token только при ACK недостаточна. После exception транзакция effect/inbox откатывается; retry-state меняется отдельным протоколом. Долгий report/AI/network call не выполняется под этим lock: handler сохраняет локальное durable intent/job, worker выполняет отдельно с собственной state machine и idempotency.

Обработка события означает durable local effect/intent, не завершение внешнего email/LLM. Global delivered означает completion всех зафиксированных обязательных consumers; publication и external-effect completion — другие состояния. Inbox retention покрывает максимальное окно replay, а не только обычные retries. Payload access ограничен назначенными получателями, catalog не распространяет PII всем подписчикам.

Envelope содержит event_id/name/version, producer, occurred_at, correlation/causation, typed scope, aggregate_id/revision и минимальный payload. Событие — факт после commit; синхронный veto/prescreen нельзя превратить в событие после публикации. Ordering определяется aggregate revision и consumer policy; один глобальный порядок всех событий не обещается. LISTEN/NOTIFY как transport не вводится, действующий запрет сохраняется.

Основание: existing outbox/inbox, но event-wide claims/изменяемый registry требуют переделки. Outbox не отменяет duplicates. [AWS: transactional outbox](https://docs.aws.amazon.com/prescriptive-guidance/latest/cloud-design-patterns/transactional-outbox.html). `SKIP LOCKED` применяется к коротким claims, не для получения согласованного бизнес-отчёта. [PostgreSQL 16: SELECT](https://www.postgresql.org/docs/16/sql-select.html).

RabbitMQ — возможная последующая замена transport adapter при доказанном backlog/DB overhead или необходимости отдельной доступности транспорта. Независимые процессы не требуют брокера автоматически; его publisher confirm не равен consumer processing. [RabbitMQ: confirms](https://www.rabbitmq.com/docs/confirms).

## W1. Межсервисные операции

| Связь | Новый контракт и владелец | Поведение при отказе |
|---|---|---|
| AiCore → Billing | commerce reserve/capture/release/status по operation ID; ledger только commerce | Timeout = неизвестный исход, query/reconcile; повтор не делает второй reserve |
| AI → School/Content | Owner выдаёт минимальный consent/data snapshot и принимает результат командой | Нет данных/consent — run не начинается; AI сам не пишет чужую оценку/публикацию |
| Content/Marketplace → Moderation | Verdict по content hash/version, policy version и request ID | pending/incomplete/reject/timeout не разрешают публикацию |
| Government/Academy/School → Moderation | Prescreen DTO; текущая версия request, completion status и evidence | Поздний результат старой версии не подтверждает новую; человек действует в рамках явной FSM |
| Clubs → Journal | Batch interval/participant read с clear/conflict/unavailable/not_applicable | У school_id NULL проверка school overlap неприменима; block при unavailable не превращается в clear |
| Clubs ↔ Community | Связь optional community ID и команды владельцев, события удаления/отзыва | Клуб существует без community; недоступность социальной части не удаляет клуб |
| Tutoring/Content → Commerce | Entitlement/reservation protocol вместо чтения billing tables | Платное действие не выдаётся по устаревшей положительной проекции |
| Analytics ← внешние источники | Versioned minimal facts для своих read models | Видна свежесть/incomplete; чужие ORM не загружаются |
| Домены → Notifications | Recipient intent с owner authorization reference/минимальным payload | Durable retry; чувствительная информация проверяется владельцем перед отправкой |
| Домены → Showcase | Explicit publish/withdraw по object/version | Поздняя публикация не отменяет новый withdrawal; закрытые данные не копируются |
| Platform → домены | Idempotent lifecycle commands с scope/purpose/deadline; owner ack | Erasure не complete, пока обязательный owner не подтвердил завершение |
| Admin → владельцы | Аудируемая команда с principal/reason/idempotency | BFF не делает прямую SQL-запись в обход неработающего владельца |

Эта матрица — смысл основных seams. [service-catalog.json](service-catalog.json) содержит также все 99 declared dependencies старого registry с назначением сервисов. Они не считаются разрешёнными API автоматически: A1 классифицирует фактические ports/raw SQL/DI, включая связи вне declared DAG, в полный ledger с привязкой к этим контрактам и owner task.

### Резервы и платные задания

AI сначала записывает свой intent/operation ID, затем вне DB-транзакции запрашивает commerce reserve, фиксирует reservation reference и запускает worker. Commerce атомарно предотвращает перерасход. Provider LLM idempotency применяется, если поддерживается; неопределённый внешний результат не повторяется вслепую. Metering/capture/release имеют отдельные durable transitions и reconciliation. Reservation expiry не освобождает уже принятую в исполнение операцию молча: commerce проверяет состояние/lease protocol и ставит uncertain на разбор при отсутствии подтверждения. Нельзя одновременно capture и release; winner определяется ledger owner.

Capture и выдача результата — согласуемые этапы, не общая распределённая транзакция. Until entitlement/capture outcome подтверждён, платный результат не публикуется. Compensation имеет собственные повторы и может требовать оператора. Saga не даёт ACID isolation. [Microsoft: saga](https://learn.microsoft.com/en-us/azure/architecture/patterns/saga).

### Prescreen и публикация

Owner хранит draft/pending, immutable content revision, moderation request ID и verdict. Текст не становится доступным, пока обязательный verdict не подтверждён. Изменение материала инвалидирует решение. Необязательный AI-enrichment не открывает обход mandatory moderation; crisis path обязан работать при отказе AI/commerce. Решение привязано к версии policy/evidence; отдельный revoke запускает снятие с публикации. Контракты должны определить, какое решение действует при публикации, без заявления о глобальной атомарности всех независимых policies.

### Кружки и расписание

Существующий LessonOverlapCheck — проверка текущего состояния, не доказанная глобальная блокировка расписания. Перенос в network API сохраняет explicit outcomes off/warn/block и unavailable. Если продукт требует запрещать также последующие конфликтующие изменения школьного расписания, это отдельный двусторонний reservation/invariant; не приписывать такую гарантию текущей функции. Школьный booking/room invariant остаётся внутри school; club membership принадлежит academy.

## O1. Процессы, storage и эксплуатация

HTTP, consumer и heavy worker масштабируются отдельно по профилю. Scheduler каждого владельца регистрирует только его задачи; несколько реплик координируются lease на `(runtime, task)`. Вызов обычного класса с именем Job не считается dispatch: report builders и AI execution получают настоящие durable jobs. Worker timeout/lease/retry согласованы; graceful stop и принудительный kill покрываются тестами.

Files storage принадлежит Files; сервисы не разделяют весь Laravel storage volume. Остальные используют private temp/export paths с TTL, runtime/release-specific cache/config/route files, Redis prefixes и свои cookies/audiences. Persistent exports хранятся через Files с повторной проверкой доступа при выдаче.

Health разделяет liveness, локальную readiness и готовность бизнес-возможности. Недоступный необязательный AI не выключает health школьного журнала; недоступная обязательная Identity не позволяет защищённой команде ложный успех. Learning skeleton показывает доступные capabilities, а не готовность отсутствующего продукта.

Connection budget рассчитывается для суммы HTTP/worker/relay/отчётов всех profiles; устанавливаются pool/statement/lock timeouts и ограничения тяжёлых запросов. Метрики: queue age по consumer, retries/DLQ, expired leases, transaction time/lock waits, DB CPU/I/O/connections, p95 команд, freshness/generation lag и uncertain external effects. A1 фиксирует baseline/нагрузочный набор; D2 сравнивает при той же нагрузке и публикует budget до допуска. Ускорение от разделения заранее не обещается.

## O2. Релизы и критерии совместимости

Существующий immutable build переиспользуется. Каждый runtime выбирает image digest независимо; manifest включает composition hash, package provenance, contracts/catalog versions, schema range и required capability states. Schema migration выполняется отдельно; smoke идёт под runtime-role. Rollout не удаляет payload decoder предыдущих pending events и не делит cached files разных runtime/revision.

До первого production запуска можно согласованно сменить baseline на чистой тестовой установке. После появления независимых релизов нужны additive schema/API changes, consumer/provider verification поддерживаемых N/N+1, pending events и drain старых workers. Code rollback не выполняет destructive down migration. K1/K2 SQL signatures поддерживают потребителей в объявленном окне; DDL release координируется явно.

Общая БД восстанавливается согласованно для всех сервисов; восстановление одной schema из старого backup не считается безопасным rollback отдельного продукта. Runbook включает paused dispatch, восстановление, проверку outbox/inbox/reservations, reconciliation внешних эффектов и возобновление. Независимый restart приложения и независимый point-in-time restore данных — разные возможности.
