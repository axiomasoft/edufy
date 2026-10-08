# A1 — данные, ownership и SQL seams

Статус: статический реестр построен и воспроизводимо проверен; повторное
независимое ревью подтвердило исправление RV-A1-01 без новых блокирующих
замечаний в проверенном data scope. Общую приёмку A1 ведёт интегратор.
Это не доказательство применённой схемы,
работы PostgreSQL или готовности capabilities. Исходники приложения,
миграции и БД в этой ветви работы не изменялись.

## Результат и воспроизведение

- `scripts/hybrid/discover-data.py` строит
  `architecture/manifests/data-ownership.json`,
  `architecture/ledger/data-links.json` и
  `artifacts/A1/data/discovery.json`.
- `python3 scripts/hybrid/discover-data.py --check` пересчитывает результаты
  в памяти, отвергает drift, неизвестный объект/владельца, неразрешённый
  обнаруженный candidate и устаревшую ручную атрибуцию. Ничего не пишет.
- `python3 scripts/hybrid/test-discover-data.py`: 14 проверок без Laravel/DB.
  В том числе инъекция неизвестной таблицы и динамического Schema::create
  только в памяти, group use/alias, вложенные выражения и комментарии,
  package load state, ошибочная атрибуция следующему sessions trigger,
  исторические префиксы и технические carriers.
- Точные команды, stdout/stderr, duration и exit status:
  `artifacts/A1/data/checks.json`. Ручные решения со source/line/SHA-256:
  `artifacts/A1/data/manual-attribution.json`.

Parser использует `scripts/hybrid/data-sql-scan.php`, который вызывает
чистый `scanPhp` из `scripts/hybrid/token-scan.php`; нужны Python 3 и PHP
CLI с tokenizer, application bootstrap отсутствует. Границы PHP методов
берутся из tokens: из `up()` рекурсивно включаются статически названные
same-class helpers, даже определённые после `down()`. `down()` и его
отдельные helpers не добавляют действующий DDL.

Все 207 модульных, 2 root и 19 package migrations перечислены отдельно,
включая создаваемые/изменяемые объекты, references, delegated settings
effects и три пустых Government marker migrations. Framework repository
`migrations` и его sequence имеют отдельное evidence в
`DatabaseMigrationRepository::createRepository`.

Обнаружено 566 записей объектов: 168 исходных таблиц, 3 динамических
семейства партиций, 12 явных/выводимых sequences, 15 функций, 99 triggers,
266 именованных CHECK/EXCLUDE/FK/UNIQUE constraints, 1 extension и 2 ссылки
на отсутствующие таблицы. Из triggers 81 — ожидаемые регистрации через
каталог FK, 18 — явный DDL. Это инвентарь деклараций исходников, не снимок
живого каталога. Views не обнаружены; это не утверждение об отсутствии
вручную созданных views в неизвестной БД.

425 деклараций FK разделены на 225 внутри owning service и 200 между
сервисами. Ledger сохраняет конкретные source/line/hash, consumer/owner,
current mechanism/atomicity, target, slice и verification. Lexical table
tokens отмечены `table_token_candidate`, а не доказанным SQL вызовом;
482 tokenized raw SQL calls сохраняют table/sequence/function/regclass
references и неизвестные/dynamic relation identifiers.
model query/table resolution, query builder, FK и вручную проверенные
K1/K2/G1/maintenance seams имеют отдельные виды evidence. Последующие DROP
и порядок применённых миграций требуют сверки A3, поэтому эти числа не
объявлены числом действующих constraints.

Проверено 147 модульных table declarations и 15 package models. Один
`RelatedSchoolTenancyFixture` явно исключён из runtime объектов: его
`@internal` назначение — проверять trait в PHPStan, таблица и callers
отсутствуют. Исключение hash-bound и остаётся видимым в discovery.

## Владельцы и package carriers

Владелец определяется создающей миграцией и моделью. Например,
`idt_school_staff` принадлежит Contingent, `idt_knowledge_map` — AiCore,
`org_regions` — Government, `jrn_school_analytics_daily` — Analytics.
Префиксы не используются как правило назначения владельца.

AzGuard core: 6 миграций, provider вызывает `loadMigrationsFrom`.
AzGuard context: 2 миграции только публикуются; автоматической загрузки
нет. Chatom: 11 миграций, загрузка и возможность публикации; 7 таблиц
создаются через `PanelTablesBuilder`, его локальные FK также перечислены.
Installed source не считается доказательством выполненной migration.

AzGuard legacy tables имеют technical steward Platform и состояние
`legacy_mixed_product_grants`. Единая целевая schema им не назначается:
semantic stores перечислены только для доказанных владельцев — Identity
для account/admin правил, SchoolOrg/Contingent для school membership,
Government для ministry membership. Чтение direct grants Moderation
сохраняется в ledger как существующая зависимость. Общая библиотека не
означает общий state, и Identity не объявлен владельцем всех grants.

Chatom tables принадлежат Messenger/community. Его package outbox не
подменяет межсервисный E1 transport.

Root cache/cache_locks/jobs/job_batches/failed_jobs и Platform
outbox/inbox/audit имеют явные будущие service-owned technical instances.
Им не назначается первый бизнес-модуль из массива профиля: code owner —
kernel, migration owner — техническая композиция сервиса, creator role —
его migrator. Admin допускает только cache/cache_locks/migration metadata;
его storage/schema choice остаётся A3, бизнес-таблиц и auth sessions нет.
Identity sessions/password reset принадлежат Identity.

## Обязательные переходы

**K1 / B2.** Исходная функция проверяет alias после `SELECT ... FOR SHARE`,
но не `NOT FOUND`. У обычных ссылок существование пока обеспечивает FK;
у sessions FK специально отсутствует. Генерация triggers через
`pg_constraint` перестанет находить связи после удаления cross-service FK.
Нужны явный реестр reference registrations, проверка отсутствующего ID,
согласованные locks с merge и прежние outcomes гонки. Уже существующие
исторические ссылки не переписываются; новое/изменённое значение требует
canonical guard; online auth и domain membership проверяются отдельно.
Функция принадлежит Identity, регистрация — модулю ссылки. Широкий
SELECT/UPDATE users не является временным решением.

**K2 / B3.** Строгие binding seams Contingent/Government/Clubs помечены
`blocked_until_B3`: `files.commit_binding_v1` не существует. Текущие
локальные adapter calls в общей транзакции нельзя просто заменить receipt
с последующим revoke. Требуются prepare до транзакции и узкая capability с
caller-role/object/actor/version/expiry, locks, clean-at-commit,
rollback/rebind/revoke tests. Broad grants не добавляются.

**G1 / C2.** Government синхронно вызывает SchoolOrg denorm writer.
Цель — versioned event и eventual school projection; authority юрисдикции
остаётся Government. Изменение старой history+denorm atomicity явно записано.

**Runtime DDL / A3+B4.** AiCore создаёт недельные partition tables;
Billing backfill отключает/включает append-only trigger; общий Platform
retention adapter detach/finalize/attach/drop работает по трём проверенным
parent families — audit_log, notifications, ai_task_payloads.
В реестре сохранены caller policies, OID/checkpoint и recovery требования.
DDL переносится в owner maintenance/deployment LOGIN; обычный console
не получает это право. DETACH CONCURRENTLY/FINALIZE не помещается в SQL
function. Kill Billing между disable/enable — отдельный recovery scenario.

**Отсутствующий learning / C3+C4.** `ListingPublicationGuard` читает
`crs_courses` и `crs_steps`, но их migrations/models отсутствуют и guard
при отсутствии возвращает true. Владение Tutoring подтверждено строкой 24
module map; объекты отмечены `absent_table_reference`, capability blocked.
Они не входят в 168 таблиц и не становятся фиктивной готовностью learning.

## Пределы и зависимости

44 обнаруженных динамических candidates сохранены; 10 ручных решений
сопоставляют их с конкретными владельцами/семействами. Нет необъяснённого
unknown ownership. Это ограниченный PHP/SQL source extractor: PHP token_get_all перечисляет
SQL calls и границы методов, balanced expressions и явный resolver
разбирают известные формы SQL, не полный AST/call graph, PHP evaluator или
обещание completeness на произвольном новом синтаксисе. Неизвестные
обнаруженные expressions остаются candidates и останавливают check.

Actual names/counts партиций, implicit sequences, применённые FK,
environment-specific package table configuration и grants доказываются
только disposable PostgreSQL catalog/install matrix A3. Optional Chatom
extension/per-panel builders не создают таблицы сами по себе; здесь
перечислены реально supplied default migrations, а schema генераторы
остаются package source dependencies.

Discovery читает 1813 source/config/provider inputs. Сравнение с прежним
inventory: 1764 одинаковых хеша, 48 новых покрытых inputs, один изменённый
`ModuleRegistryReader` из параллельной A1 catalog работы. Полный список —
`artifacts/A1/data/inventory-comparison.json`. Revision/provenance и legacy
DB baseline относятся к общему A1 отчёту; parser tests их не заменяют.

Зависимости: catalog `service-catalog.json` даёт module→service/schema;
`boundaries.md` и R2/K1/K2/G1/E1 задают нормативную цель; installed vendor
AzGuard/Chatom и Laravel дают package/framework evidence. Consumers
manifest используют только `kind=table` + exact `name`/`owner_module`.
После чужих изменений входных исходников интегратор повторяет generation,
`--check` и catalog checks. Последующие владельцы работ: A3 schemas/roles/
maintenance/install, B1 local transport carriers, B2 Identity/grants/K1,
B3 Files/K2, B4 retention/settings, C2 jurisdiction, C3/C4 learning gap.

## Поправки независимого ревью

Первая версия пропускала sequence/function dependencies, динамический SQL
FROM и helper bodies после down(). Исправлено в A1: `nextval` в
`CachedSettingsRepository:180` связан с `sequence:set_value_revisions`;
`AiTaskPayloadRetentionPolicy:69` связан с ai partition family по
expression-specific ручной атрибуции; Billing
`replaceStatusDomain:54` добавлен в evidence изменения constraint.
Новые regressions отвергают неизвестный raw SELECT, проверяют конкретные
sequence/family ссылки и включение helper после down без down-only DDL.
Итоговый data ledger содержит 3805 links. Независимый reviewer
`/root/a1_review_catalog_data` повторно проверил контрпримеры и 14 tests:
RV-A1-01 закрыт. Общий combined gate и фиксация A1 остаются интегратору;
parser PASS не закрывает A1 автоматически.
