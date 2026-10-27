# PLAN2 P4.6 — независимое продолжение, 2026-10-27

P4.6 остаётся **in_progress**, родительская приёмка не установлена.
Item base перед изменениями: `b68a40d016c7bcd505766f1e9bd4175130c27212`.
Во время работы параллельный reviewer изменил Contingent и HEAD;
коммит этой работы не создавался. Shared planner и его handoff не изменялись.

## Реализовано

В Platform snapshot добавлены read-only aliases
`retention.<полный существующий canonical key>.days`. Например,
`retention.privacy.ai_task_retention_days.days` читает прежнее определение
`privacy.ai_task_retention_days`. Подходят только активные int-определения с
окончанием `_retention_days` или `.retention_days`; в текущих каталогах их 20.
Новые определения и хранимые overrides не создаются, запись alias через
Platform SettingsPort отклоняется. Defaults, ограничения и значения каталогов
не менялись; нулевое значение остаётся нулём.

Разрешение выполняется через существующий `explain()` в той же RR-транзакции.
Ответ включает alias, canonical source и применённый minimum key: существующий
consumer покрывает возвращённые ключи, поэтому изменения source или floor
помечают снимок устаревшим. Версия учитывает canonical source, minimum и
tombstones, hash keyset относится к запрошенным ключам. Strict freshness
сохраняется; strict minimum делает alias и source strict. Верхняя форма v1
(`version`, `values`) сохранена. Years/hours не переименовываются в days;
crisis продолжает использовать прежние годы и прежнее преобразование в policy.

Сверены реальные bindings восьми LocalDataLifecycleRegistry и пяти
SnapshotRetentionDays adapters. Notifications сохраняет composition guards.
Consumer production code остаётся на canonical ключах: это сохраняет текущие
локальные `carrier_policy_override`. AI application test проверяет реальные
bindings, canonical overrides и strict invalidation после alias response,
а также прежний отказ `during()`/`forEachContext()` до callback.
Переход consumer writes/reads на alias keys этой работой не заявлен.

## Точные файлы

- `modules/platform/Platform/src/Application/Settings/SettingsResolver.php`
- `modules/platform/Platform/tests/Feature/SettingsSnapshotTest.php`
- `modules/ai/AiCore/tests/Feature/Boundary/RetentionSnapshotConsumerTest.php`
- `audits/target-architecture/p46-independent-20261027.md` — этот отчёт.

Raw evidence и hashes: `storage/hybrid/p46-independent-20261027/summary.json`,
`baseline.json`, `alias-inventory.json`, `consumer-bindings.json`, соседние logs.
`CLAUDE.md` совпадает с hash, зафиксированным в baseline этой сессии.
`modules/school/Contingent` не редактировался; его изменения принадлежат reviewer.
Не менялись ACK/current/empty directory semantics, during/locks, старый school
directory, P4.8 cutover, контракты операций, manifests или shared ledger/planner.

## Проверки

Каждый suite запускался с `COMPOSE_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID=0
EDUFY_TOOLS_GID=0 TEST_RUN_ID=...`; suite назначает уникальный effective run ID,
берёт штатный heavy lock, ожидает healthy disposable pgsql и использует свою
`edufy_<run>_test`. Full/gate/snapshot/subagents/push не выполнялись.

| Команда после указанного env | Effective run ID | Результат |
| --- | --- | --- |
| `tools/bin/suite platform Platform application --filter=SettingsSnapshotTest` | `s203852581271` | Исходный RED: 10 PASS, 1 error, 72 assertions. Новый тест читал set_values без scope_id IS NULL; исправлен только запрос теста, guard сохранён. |
| Та же адресная команда после исправления и добавления floor dependency | `s204130590638` | 11 PASS / 76 assertions |
| `tools/bin/suite ai AiCore application --filter=RetentionSnapshotConsumerTest` | `s204228593185` | 5 PASS / 23 assertions; 6 unrelated deferred files не считаются PASS |
| `tools/bin/suite platform Platform application --filter='preserves every catalogued day retention value through mixed alias keysets'` | `s204308595548` | 1 PASS / 127 assertions; все 20 значений, alias-only и оба порядка смешанного keyset |

После добавления отдельного parity case неизменённые green cases не повторялись.
Итого 17 разных green tests / 226 assertions. Четыре suite receipts находятся
в `storage/hybrid/suite/<run>.json`. Scoped Pint на трёх PHP-файлах, затем на
добавленном parity case; PHP syntax 3/3, whitespace diff check PASS.
Это адресные application proofs, а не полная release/parent acceptance.

## Pending

- Полное consumer adoption alias keys с доказанным сохранением canonical local
  overrides, floors и freshness/invalidation. Текущие consumers читают canonical
  ключи; отдельная версия/namespace overrides не вводилась.
- Решение для crisis years, если потребуется новый day-valued API: сейчас
  единицы и прежний ключ сохранены, day alias отсутствует.
- Эквивалентные ACK/current/empty semantics directory и cycle-safe traversal;
  inventory `platform.tenants.read` сам по себе этого не доказывает.
- `during()` с owner policy locks через необратимый I/O, traversal и закрытые
  Notifications capabilities. Отказы до callbacks сохранены.
- Deployment endpoints, per-pair credentials и явные machine grants; rollout
  не выполнялся.
- Регистрация новых receipts в shared planner/ledger его единственным writer,
  формальная приёмка units/P4.6 и независимое review P4.12.
- Реальный image/release smoke и финальные проверки P7.3.

P4.8 cutover этой работой не затрагивается.
