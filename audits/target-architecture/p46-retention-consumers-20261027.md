# P4.6 — локальные retention day consumers, 2026-10-27

Продолжение `aafd2258` и [исходного аудита](p46-independent-20261027.md).
P4.6 остаётся **in_progress**, родительская приёмка не установлена.
Shared planner/ledger и handoff не изменяются этой работой.

## Реализовано

Пять локальных `SnapshotRetentionDays` (AI, Marketplace, ContentStudio,
Government, Notifications) запрашивают `retention.<полный canonical key>.days`
для прежних ключей с окончанием `_retention_days`/`.retention_days`.
Значение не преобразуется; прежний guard конечного положительного int сохранён,
включая прежний отказ для нуля. Уже переданный alias не оборачивается повторно.
Years/hours/floor keys передаются без изменения; crisis policy и её прежнее
преобразование лет не редактировались.

`ReadsPolicySnapshot` применяет к alias существующие canonical
`carrier_policy_override`, сохраняя порядок contour → finer scopes. Canonical
put/forget остаются в прежнем namespace. Put/forget alias отклоняются до записи.
Значения alias читаются из покрытого snapshot: canonical-only cache не выдаётся
за покрытие alias, в транзакции uncovered alias по-прежнему fail-closed.
Freshness, pull/no-pull, strict metadata, keyset coverage и invalidation algorithm
не менялись. Canonical source/minimum keys, возвращённые owner, остаются в keyset.

Marketplace локально указывает точную существующую связь
`privacy.mkt_live_recording_retention_days` →
`privacy.mkt_live_recording_floor_days`. Общий reader сохраняет returned minimum
в `floors` canonical setting; прежний parser только `_floor` этот ключ пропускал.
Чтение canonical/alias после local overrides применяет этот minimum, в том числе
к ранее допустимому override после повышения floor. Связь не выводится из
суффиксов и не переносится в chassis как бизнес-константа. Реальный HTTP pull
commerce → Platform проверяет returned values, coverage и floors, отказ записи
ниже minimum, допустимую canonical запись и invalidation по minimum key.

Notifications composition guards сохранены: adapter подготовлен к alias,
но закрытый `RetentionDays` capability не включён. Его alias delegation и
composition проверяются существующим unit-файлом. `during()` всех пяти adapters
по-прежнему отказывает до callback; owner policy locks не заменялись snapshot.

Новых test-файлов в итоговом изменении нет. HTTP case добавлен в существующий
Marketplace `RetentionSnapshotConsumerTest`; его owner fixtures включают
Identity/commerce/Platform. `CommittedDatabase` даёт HTTP case реальные commits
в run-owned DB, остальные cases явно используют транзакции. Общий test ledger
не редактировался.

## Проверки

Raw logs: `storage/hybrid/p46-alias-consumers-20261027/`.
Каждый suite запускается с `COMPOSE_DISABLE_ENV_FILE=1`,
`EDUFY_TOOLS_UID=0`, `EDUFY_TOOLS_GID=0` и уникальным `TEST_RUN_ID`;
suite назначает собственный уникальный effective ID, держит штатный heavy lock,
ожидает healthy disposable PostgreSQL и использует `edufy_<id>_test`.

| Адресный suite/filter | Effective run ID | Итог |
| --- | --- | --- |
| AI application / `RetentionSnapshotConsumerTest` | `s205343619777` | 8 PASS / 36 assertions |
| Marketplace application / `RetentionSnapshotConsumerTest` | `s205731629938` | 6 PASS / 36 assertions |
| ContentStudio application / `RetentionSnapshotConsumerTest` | `s205805631906` | 3 PASS / 12 assertions |
| Government application / `RetentionSnapshotConsumerTest` | `s205822633543` | 4 PASS / 15 assertions |
| AI unit / alias units, years/hours, unavailable/during | `s205840635152` | 10 PASS / 36 assertions |
| Marketplace unit / alias units, unavailable/during | `s205842635497` | 9 PASS / 28 assertions |
| ContentStudio unit / alias units, unavailable/during | `s205845635965` | 9 PASS / 28 assertions |
| Notifications unit / `LocalLifecycleConsumerTest` | `s205848636364` | 3 PASS / 10 assertions |
| Moderation application / три адресные snapshot regression cases | `s205853637023` | 3 PASS / 13 assertions |

Итого **55 разных green tests / 214 assertions**. Deferred files в receipts
не считаются PASS. Машиночитаемый `summary.json` содержит точные команды,
effective IDs, DB traces, пути logs и `storage/hybrid/suite/<id>.json` receipts.
Scoped Pint и PHP syntax **16/16** выполнены только для изменённых PHP-файлов;
последняя форматная правка — порядок imports в Marketplace test.
Whitespace diff check PASS. `CLAUDE.md` сохранил исходный SHA-256
`91b875564c21e2b41c767e8ca93b861cdf8605959ac6d1434608554a636d7eed`.
Planner handoff обновился параллельным writer во время работы; эта сессия его
не редактировала и не включает в scoped commit.

Сохранены исходные RED/refusals новой тестовой обвязки: AI fixture использовала
текст вместо UUID; отдельный новый Marketplace test-файл не имел ledger status;
при переносе case в существующий файл была исправлена скобка; owner fixtures
дополнены Identity для прежних canonical accounts. Guards и production SQL
constraints не ослаблялись. Refusals до выполнения tests не считаются PASS.

Full suites, gate, workspace snapshots, subagents и push не выполнялись.
Это scoped proofs, не full release/parent acceptance.

## Точный pending

- Переход пяти adapters выполнен. Это не включает runtime включение закрытой
  Notifications composition и её partition maintenance: последняя по-прежнему
  читает canonical local override с прежним fallback 365. Для этой DDL-ветки
  нужен отдельный доказанный owner-lock/freshness protocol.
- Files byte purge по-прежнему имеет прежний `days=730` и `FileRetentionLock`;
  новый snapshot read через необратимое provider I/O этой работой не вводился.
  Прочие lifecycle paths вне пяти adapters не заявлены мигрированными.
- Новый day-valued API для crisis years/hours не спроектирован и не требуется
  для этих alias consumers; прежние units и keys сохранены.
- `during()` с owner policy locks через необратимый I/O, cycle-safe traversal и
  `forEachContext()` остаются pending. Отказ до callbacks сохранён.
- ACK/current/empty directory semantics, deployment endpoints/credentials/
  machine grants, formal units/P4.6 acceptance и независимое P4.12 review
  остаются pending прежнего аудита. Реальный image/release smoke и P7.3
  не выполнялись. Регистрацию новых receipts в planner/ledger делает его writer.

Contingent, ACK directory, `CLAUDE.md`, planner и P4.8 cutover не редактировались.
