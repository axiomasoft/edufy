# Детализация фазы A

Дата: 2026-10-08. Статус: **принят; A1 допущен к реализации**.
Независимое первичное и повторное ревью: [A-detail-review](A-detail-review.md).
Основание: `plan.md`, `waves/A-foundation.md`, `contracts.md`,
`architecture-verification.md` V1–V7. Эта детализация не меняет бизнес-цели.

## Исходное состояние и карта выполнения

Исходное дерево целиком сохранено в `94bae3c5a1955a993d90527686206cadb0d3e3ac`.
Коммит и девять предшествующих неопубликованных коммитов отправлены в
`origin/main`; hash проверен через `git ls-remote`. Рабочая ветка:
`feat/edufy-hybrid-2026-10-08`. Insiders исключён из чтения и изменений.
Swiss Knife Man не является источником workflow или команд этой программы.
Ранее записанная остановка снята новой командой владельца на всю программу.

| Срез | Зависимости | Результат | Исполнители | Независимая проверка |
|---|---|---|---|---|
| A1 | исходное сохранённое дерево | единственный машинный канон, полный ledger, baseline, нормативные переходы | composition, DB inventory, domain/contract attribution | другой агент + root сверяет discovery и evidence |
| A2 | принятый A1 | закрытые bootstrap всех 15 профилей; раздельные составы кода и кеши | composition; owners providers по непересекающимся путям | отдельный reviewer, cold/cache/package/foreign-code negative matrix |
| A3 | A1; manifest A2 | реальные owner schemas/migrations и минимальные runtime roles | DB; владельцы миграций | отдельный reviewer + disposable PostgreSQL CRUD/denial/install matrix |
| A4 | A2/A3 | безопасный module/application и service PostgreSQL runner | test tooling; domain fixtures | отдельный reviewer + concurrent/preflight/FK/discovery matrix |
| A5 | A1/A4 | versioned contracts, impact graph, task envelope, CI | producer/consumer contracts; CI | отдельный reviewer + реальные adapter/provider tests и deliberate break |

Следующие фазы: B зависит от каркаса A и создаёт настоящие owner протоколы;
ветви C зависят от нужных контрактов B; D проверяет реальные сценарии,
релизы и восстановление. Их задания уточняются после фактических результатов
предыдущих фаз. Завершение одного среза не завершает программу.

Для **каждой** фазы A → B → C → D автоматически повторяется цикл:
детализация → независимое ревью и исправления → выполнение → независимые
implementation/phase review и исправления → следующая фаза. Автор не является
единственным reviewer; очередная фаза не требует повторного разрешения.

Независимые исследования A bootstrap, DB и tests выполняются параллельно,
без изменений кода. До реализации эта детализация проходит отдельное ревью.
Автор задачи не является её единственным итоговым reviewer. Коммиты делает
интегратор после проверки; исполнители не меняют общие status/handoff.

## Инварианты и поправки проверки

- 21 модуль распределяется ровно один раз в 14 owner profiles; admin — BFF.
  Нет runtime `core`, all-provider bootstrap или production fake fallback.
- Внутри сервиса используются локальные порты; между сервисами — wire
  API/events. Единственные бизнес SQL exceptions — K1 Identity и K2 Files.
  Технический транспорт перечисляется отдельно и не даёт общего DML.
- Бизнес-правило имеет одного владельца. Kernel содержит только явно
  перечисленный технический код; ORM Identity/Files в kernel не входит.
- V1: конечный production artifact содержит код владельца, kernel и
  разрешённые контрактные артефакты. Guard дополняет проверку состава и
  не называется sandbox. Общая основа сборки сохраняется.
- V2: идентичность кеша включает runtime/process/revision/composition.
  Несовпадение отвергается до providers. Package providers и aliases входят
  в закрытый manifest; discovery не добавляет произвольные providers.
- V3: unit/application проверки одного модуля не подменяют PostgreSQL
  доказательства связанных данных. Для настоящих local FK используется
  необходимая полная схема owning service. FK не отключаются; урезанная
  чужая бизнес-схема не объявляется интеграцией.
- V4: момент auth и повтор delayed commands уточняет B2; K1 не даёт право
  на действие. Недоступность owner не разрешает protected command.
- V5: A3 резервирует versioned capability surface и минимальные роли.
  До B2/B3 функция не эмулируется broad grants. Порядок locks, timeout,
  caller role, audit/outbox и полные actor/object/version проверки — B2/B3.
- V6: DB delivery не означает exactly-once email/payment/LLM. Получатели
  фиксируются при первой публикации; реальные recovery проверки — B/D.
- V7: число профилей не равно числу процессов/соединений. A1 фиксирует
  dataset и бюджеты по фактическим HTTP/worker/relay/scheduler ролям;
  репрезентативную нагрузку и восстановление доказывает D.

## A1 — исполняемые задачи

### A1.1 — воспроизводимое discovery и сверка

Входы: сохранённый commit, plan catalog, старый inventory, 21 module
passport, root/package migrations, registry и текущие providers/config.
Пути реализации: `scripts/hybrid/`, `architecture/`,
`plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A1/`.

1. Сравнить hashes старого inventory с текущими файлами. Разницу HEAD,
   provenance, отсутствующие inputs и изменения contents отчётить раздельно.
2. PHP token discovery учитывает imports/FQN/group use/aliases/class-string,
   container registrations/resolution, model relations, migrations/SQL.
   Текстовые SQL кандидаты не выдавать за полный AST/call graph.
3. Собрать source/line/hash inventory объектов: modules, providers, routes,
   commands, jobs/dispatch, events/handlers, FSM/guards, morph/policies,
   lifecycle/settings registrations, root/package/technical state.
4. Собрать поимённо tables/sequences/views/triggers/functions, creating и
   altering migrations, модели и SQL references. Префикс — кандидат, не
   доказательство ownership. Dynamic SQL получает ручную атрибуцию.
5. Каждый concrete seam получает ID, source evidence, consumer/owner,
   current atomicity, target local/API/event/kernel/K1/K2, contract version,
   implementing slice и проверку. Declared/import group недостаточен.
6. Отдельно проверить dynamic provider/FSM/lifecycle/settings/package пути
   и связи вне declared DAG. Неизвестный объект или неразрешённая ссылка
   остаётся открытой; A1 не закрывается с необъяснённым shared/unclassified.

### A1.2 — единственный канон и нормативные переходы

Плановый `service-catalog.json` становится input выбранных границ; новые
машинные manifests `architecture/` становятся runtime authority. Генератор
обновляет JSON view в `docs/03_Dev/design/19_MODULE_MAP.md`; runtime не читает
Markdown. Validator проверяет 21/21 modules, 15/15 profiles, уникальность
object ownership, existence путей, процессы, package provenance, полное
покрытие обнаруженных migrations/seams и разрешённых контрактных объектов.

FOUNDATION: сохранить все 33 historical statuses и связать их с новыми
work items в машинном crosswalk и execution journal этого плана. Не запускать
старое Swiss tooling и не переписывать generated views. Отдельно зафиксировать
old/new INV-83, event retry, auth/Files/test semantics и конкретные test
transitions; обновить соответствующие нормативные docs и ADR deployment.

### A1.3 — baseline, package gaps и бюджеты

Legacy baseline выполняется **до изменения bootstrap** на input snapshot
`94bae3c`, в отдельной одноразовой среде, без подключения dev Compose volumes
или исходников соседних проектов. Допустим только временный test entrypoint
с прежней композицией; он не является production profile/fallback и не
попадает в конечные artifacts. Сохранить source digest и состав среды, чтобы
после A2 сравнивать бизнес-исходы, а не разные неизвестные исходники.

Перед первым запуском добавить bounded supplement в **существующий**
`TestResourceGuard`: сверка actual LOGIN/current_user/session_user,
ownership marker БД и named legacy composition evidence. Сейчас guard
проверяет DB/host/port, но role/DB comment только create не доказывает.
Это prerequisite A1 baseline, не альтернативный runner; A4 затем расширяет
тот же guard на новые service/module роли. Невозможность доказать изоляцию
даёт blocked baseline, никакой test DDL при failed preflight не выполняется.

Адресные baseline: canonical account/race, Files binding, enrollment/transfer,
Government jurisdiction/vetting, Journal finalized statements, commerce
reserve/payout, outbox/inbox, prescreen и module discovery. До теста с
данными — фактический DSN/role/storage/run-ID guard. Каждый запуск записывает
точную команду, revision/input digest, изоляцию, duration, discovery count,
exit status и PASS/RED/blocked/static. Неисправный baseline не выдавать за
regression; неизменённое правило получает owner исправления.

Зафиксировать package availability/provenance по потребителям, включая
SocKit blocker C5. Не читать соседние проекты ради path packages: исследовать
установленную копию vendor в Edufy. Выделить дальнейшие batches по конкретным
seams/рискам. Dataset и connection budget имеют явно указанные размеры,
число процессов/replicas, суммарные соединения, reserve для migrations/admin,
statement/lock/command deadlines; значения являются проверяемой гипотезой
до D, а не выдуманным production измерением.

**Приёмка A1:** validator/discovery и ручная атрибуция без неизвестных
объектов/связей; baseline выполнен либо честно blocked с причиной; 33/33
obligations связаны; изменяемые требования и test transitions записаны;
бюджеты и package gaps имеют владельцев. Reviewer проверяет samples из
каждой discovery категории и известные динамические seams независимо.

## A2 — закрытая композиция

Пути: `bootstrap/`, `app/` composition, `config/`, `composer.json/lock`,
owner providers в `Modules/<Domain>/`, технический kernel, `docker/` build.
Точные provider/kernel paths и batches определяет принятый ledger A1.

1. Manifest loader валидирует обязательные APP_RUNTIME/APP_PROCESS и
   composition до container/provider boot; неизвестные значения — ошибка.
2. Разделить Platform kernel и stateful provider. Каждый процесс выбирает
   closed providers/routes/commands/handlers/policies/morph/FSM/lifecycle.
   Contract discovery не требует executable classes соседей.
3. Explicit package providers/aliases; отключить глобальное auto-discovery и
   AzGuard registration; owner adapters над Principal вместо чужого User.
   Composer post-autoload-dump/package:discover hooks исполняются только в
   явном build/tooling context с проверенным составом, до runtime boot.
4. **До исполнения cached PHP**, а не только до providers, проверить cache
   identity и digest; раздельные config/routes/events/services/packages/storage
   paths. Проверить cache roundtrip и подмену
   кеша другого runtime/process/revision/composition.
5. Сборка общего base и конечных owner artifacts с явным autoload/dependency
   составом. Наличие foreign executable/model в artifact — failure.
6. Каждому процессу дать назначенные entrypoints и registration trace.
   Пока seam не реализован B/C, возвращать explicit unavailable. Skeleton
   не получает behavior_ready по boot/health.

**Приёмка:** cold/cached matrix всех заявленных process roles 15 профилей,
foreign provider/ORM/import/package/cache negatives, no running neighbor.
Финальные images проверяются также D3; A2 не скрывает это за late guard.
По исходному catalog: 56 допустимых runtime/process пар, минимум 112
cold/cached запусков. Trace включает deferred providers, bindings,
routes/middleware, commands/schedules, handlers/policies, morph/FSM,
lifecycle/settings, migrations и loaded classes. Final images не наследуют
слой полного monolith с доступным чужим source; autoload metadata также
не содержит foreign executable paths.

## A3 — схемы, роли и owner migrations

Пути: `architecture/` DB metadata; `docker/postgres/`, DB tooling/config;
`Modules/<Domain>/database/`, root migrations и package adapters.
DDL изменяет только disposable targets с доказанным run-ID/DSN.

1. Создать owner schemas и integration; public_portal отличается от public.
   Runtime/migrator/function-owner разделены; admin не получает business DB.
2. Owner migration sets создают настоящие owned tables; technical carriers
   каждого сервиса принадлежат ему. Root/package tables назначить явно.
3. Сохранить local FK и удалить cross-service FK/cascades по ledger; historical
   references/canonical new references/auth различаются. K1/K2 slots остаются
   denied, пока настоящие capabilities не реализованы владельцами B2/B3.
4. Поимённые grants/default privileges для фактического creating owner;
   проверить tables/sequences/functions/views/PUBLIC/temp/search_path/role
   escalation/DDL. Runtime LOGIN без owner/superuser/BYPASSRLS/membership.
5. Разделить cache/session/queue/scheduler/storage namespaces. Runtime не
   запускает migrate; clean install использует отдельный migrator job.
6. По ledger вынести текущий runtime DDL (partition create/attach/detach,
   trigger disable/enable, retention maintenance) в отдельный owner-controlled
   maintenance/deployment job с минимальной соответствующей DDL ролью.
   APP_PROCESS=console сам по себе не даёт DDL; обычные runtime HTTP/worker/
   scheduler роли остаются без ownership/DDL. Список операций, порядок,
   timeouts и запись результата обслуживающего job проверяются отдельно.
   DETACH CONCURRENTLY/FINALIZE и другие вне-транзакционные DDL не помещать
   в SQL function как обход ограничения. Сохранить durable checkpoint,
   retry/revalidation/recovery шагов; настоящий lifecycle flow связан с B4.

**Приёмка:** install всех owner schemas на PostgreSQL 16; owned CRUD и
foreign SELECT/DML/DDL denial под настоящими LOGIN; runtime-role smoke;
negative membership/EXECUTE/PUBLIC/sequence checks; dev данные сохранены.

CRUD acceptance A3 относится к доступным owned operations; новые записи,
зависящие от ещё не реализованных canonical-reference K1 или binding K2,
явно blocked до B2/B3 и не обходят guard. Полный business CRUD proof
дополняется B/D под настоящими capabilities.
Дополнительно: runtime maintenance-DDL denial и положительный тест разрешённой
owner maintenance операции; работа retention не ломается после отзыва DDL.

## A4 — runner и уровни доказательства

Пути: существующие `scripts/test-module.php`, `scripts/test-resource-*`,
`tests/Support/`, `tests/bootstrap.php`, `tests/TestCase.php`, Makefile/CI;
module tests/fixtures отдельными owner batches.

1. Расширить существующий guard, не создавать обходной тестовый вход.
2. Module unit/application: только owned module и closed kernel, явные doubles,
   без чужих providers и migrations. Настоящие relational PostgreSQL cases
   исполняются в service component с необходимой полной local FK схемой.
3. Service mode: modules только owner profile и owner DB-role; remote doubles
   по contracts. Integration: явно выбранные real profiles, отдельные ресурсы.
4. Отчёт фактических providers/migrations/schema/role/endpoint/adapters/
   contract versions/revision/digest/discovery/skips. Ноль тестов — failure.
5. Каждый run имеет DB/role/schema, queue/cache/config/storage/mail/worker
   namespace. Cleanup доказывает принадлежность target текущему TEST_RUN_ID.
   Preflight дополнительно проверяет фактический LOGIN/current_user,
   owner marker БД, schemas/search_path и cache provenance до providers/DDL.
6. Существующие product tests сохраняются/переатрибутируются по требованиям;
   урезанные reference fixtures не заменяют local FK invariants.

**Приёмка:** 21 owned module command (Library/Tutoring явно skeleton),
Journal/Government одновременно и два Journal run без collisions;
dev DSN/foreign run-ID/zero discovery/production fake negatives;
реальные local FK/invariants в service suite. Новые команды документируются.

## A5 — контрактный каркас, impact и CI

Пути: `contracts/` versioned wire artifacts; owner outbound adapters/provider
tests; `architecture/` impact/task metadata, `.github/` и test tooling.

1. Producer wire schemas/errors/idempotency/provider states независимы от
   ORM/closures/handler names; consumer expectations используют настоящий
   outbound adapter, включая serialization/auth/headers/timeouts.
2. Doubles имеют success/reject/unavailable/timeout/duplicate/stale. Сохранить
   previous-version артефакт отдельно от текущих PHP DTO.
3. Ledger-derived impact graph и task envelope: module/service/paths/pinned
   contracts/checks/resources/forbidden. Unknown dependency расширяет проверку
   и требует attribution; её нельзя тихо исключить.
4. CI выбирает module/affected contracts; kernel/bootstrap/package changes
   вызывают composition matrix; DDL/capabilities — PostgreSQL boundary.
   Guarded resource entrypoint обязателен и в CI; architecture/contract
   failures делают обязательный job RED, без continue-on-error обхода.
5. Намеренный provider/schema break, foreign import и unknown seam действительно
   завершают gate ошибкой; исправление даёт зелёный результат.

Доказательства A5 относятся к реально существующему wire/transport каркасу:
serializer/decoder, auth/idempotency headers, error vocabulary, closed
unavailable handler для пока не реализованного owner, version compatibility
validator и его negative fixtures. Для каждого seam отдельно записываются
`declared`, `adapter_verified`, `provider_verified`, `behavior_verified`.
Проверка generic serializer или unavailable handler не считается проверкой
положительной бизнес-команды. Реальные owner states/positive handlers и
соответствующий consumer/provider proof выполняются B/C по ledger; они
остаются pending, не создавая зависимость A5 от завершения B/C. Structure
result явно перечисляет доступные и pending capabilities. Контрактный break
проверяется на настоящем adapter/schema каркаса, а B/C дополняет те же gates
подтверждёнными бизнес-сценариями, не заменяет их self-consistent stub.

**Приёмка фазы A:** для каждого из 15 profiles separate structure result
с доказательствами A2–A5; behavior/release остаются отдельными status.
Все обнаруженные seams имеют owner B/C slice; общий runtime отсутствует.

## Сохранение состояния и откат

После каждого проверенного batch: scoped commit, evidence link, review/fix
record, remaining dependencies, точный следующий шаг в status/handoff.
После каждого среза: независимое implementation review, исправления,
проверка acceptance всего среза. После A: независимое phase review.
Ошибки проверок исследуются и исправляются; RED не становится GREEN по отчёту
исполнителя. Revert касается code/manifests; destructive cleanup/down DDL
в dev/prod запрещён. Только disposable test targets можно пересоздавать.
