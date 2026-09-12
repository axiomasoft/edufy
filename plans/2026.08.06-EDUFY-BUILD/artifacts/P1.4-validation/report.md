# P1.4 — Platform acceptance, 2026-09-12

Platform-ядро реализовано в порядке A → B → C → D. Контракты не зависят от других модулей; TenantContext/SettingsPort/StateMachinePort/AuditPort зарегистрированы scoped. Singleton-реестры не удерживают tenant state.

- Tenancy: явный platform-контекст, unset fail closed, восстановление в finally, query-time глобальный scope. INSERT/UPDATE/DELETE и присвоение school_id проверяются; каждый JOIN alias требует собственного tenant-предиката. Неоднозначный OR/UNION/CTE и raw school SQL вне поимённых write sites закрыты отказом. fresh/refresh сохраняют scope. Arch обходит физическую схему и все модели; партиции исключаются как дочерние носители. Arch запрещает удаление scopes, raw PDO, raw expressions и raw set_values вне allowlist.
- Settings: нормативные 8 ступеней, только platform активен; остальные активируются владельцами после регистрации физического носителя/authorize callback. Первое попадание по precedence, scope_levels фильтруются, JSON не сливается, типы/constraints/platform_minimum проверяются при чтении и записи. Ключ кэша включает полную цепочку; TTL 60 секунд; генерация меняется afterCommit, callback зарегистрирован внутри транзакции. В транзакции кэш не читается/не публикуется. Отказ cache даёт DB fallback; при отказе invalidation stale value истекает за 60 секунд. set_values пишет только repository; школьное model-чтение закрыто, resolver проверяет принадлежность scopes. billing/privacy и editable_by закрыты для school-контекста до actor-policy P2.4.
- FSM: именованные рёбра, topology → Guard → Policy → Action → CAS status → audit в одной транзакции. Status UPDATE, включая AS alias/ONLY, запрещён вне private named write site. Action exception откатывает эффекты и статус. Это минимальная синхронная опора D21, без durable engine.
- Audit: bigint id + timestamptz created_at составляют полный ключ партиции. Repository INSERT RETURNING и find(AuditKey); модель чтения scoped, append-only, instance save/update/delete, find(id), queue serialization запрещены. Sensitive-read пишет событие до callback; внешняя транзакция отклоняется до доступа к PII, чтобы read-событие нельзя было откатить после раскрытия данных.

На каждую Platform-таблицу есть UUID7-модель/фабрика, кроме audit_log с bigint/composite key. SetValue/AuditLog factories используют порты записи. set_scope_levels создаётся первым. Миграции содержат frozen таблицы/SQL, timestampsTZ, UNIQUE NULLS NOT DISTINCT и проверки scope pairing. FK set_values.updated_by/audit_log.actor_id → users и audit_log.school_id → org_schools оставлены P2.2 согласно D235.

| Проверка | Результат | Доказательство |
|:--|:--|:--|
| make test ARGS="tests/Feature/Platform" | 22 теста, 67 assertions, GREEN | [feature.log](feature.log) |
| make test ARGS="--testsuite=Arch" | 5 тестов, 168 assertions, GREEN | [arch.log](arch.log) |
| Реальная модель audit_log без tenancy scope | RED, модель удалена; итоговый Arch GREEN | [negative-scope.log](negative-scope.log) |
| Реальный withoutGlobalScopes вне allowlist | RED, модель удалена; итоговый Arch GREEN | [negative-bypass.log](negative-bypass.log) |
| Deptrac --fail-on-uncovered | violations 0 / uncovered 0 | [deptrac.log](deptrac.log) |
| PostgreSQL Platform apply → rollback → apply | Все четыре миграции GREEN | [ddl.log](ddl.log) |
| Четыре таблицы и текущая/следующая партиции | set_scope_levels/set_definitions/set_values/audit_log; audit_log_y2026_m09/m10 | [ddl.log](ddl.log), [partitions.log](partitions.log) |
| Safe test-artisan actual migrate:status | GREEN, фактическая БД edufy_test | [test-artisan-status.log](test-artisan-status.log) |
| Pint | 41 изменённый PHP-файл проверен, style исправлен | [pint.log](pint.log) |
| Carry forward | 156 файлов, MISSING 0, GREEN | [carry.log](carry.log) |

Независимый bounded code-review (frontier/xhigh, read-only) выявил межшкольный JOIN, aliased status UPDATE, bulk SetValue write/read, rollbackable sensitive audit и отсутствие privilege checks. Все пять закрыты; воспроизводящие негативные тесты включены в текущий GREEN-прогон. Отдельный cache outage/TTL тест проверяет восстановление актуальности, а commit/rollback — реальными внешними PostgreSQL-транзакциями.

Prerequisite repair P1.3: в исходном рабочем дереве отсутствовал target make test-artisan, хотя он требовался планом. Добавлен отдельный scripts/run-test-artisan.php и target: принудительный testing env, фактическая *_test DB проверка, изолированный storage, отказ при config cache. Exact migrate:status повторён GREEN; квалификация [repair.json](repair.json). Безопасный test-artisan заменяет dev Artisan для DDL согласно специфичному D235. Выполнение Platform DDL сильнее одного pretend: применено, откатилось и повторно применилось на PostgreSQL 16.

Общий rollback выявил существующий дефект vendor azguard migration: down() не удаляет roles, повторный полный apply падает duplicate table. Vendor не менялся; приемочный цикл ограничен --path=Modules/Platform/database/migrations. Это ограничение стороннего bootstrap, а не незавершённая Platform-миграция. Последующие DatabaseMigrations-тесты пересоздали тестовую схему полностью и прошли.

Исходное дерево было dirty: P1.3 tooling, плановые проекции и skills уже изменены до запуска. Новые исполнительские изменения ограничены Platform, его тестами, factory autoload, bookkeeping P1.4 и квалифицированным prerequisite repair. В scoped commit входят только изменения этого запуска. Foreign baseline остаётся в рабочем дереве.

P1.4 не создаёт SchoolOrg/Identity tables, события/outbox P1.5, полный seed P1.6, UI или durable FSM. P2.2 замыкает FK; P2.4 доказывает реальный school cascade и подключает авторизацию актора. Владельцы волн обязаны регистрировать scope carriers/authorize callbacks и вызывать sensitiveRead на соответствующих поверхностях. Новых Pending Work внутри P1.4 нет.
