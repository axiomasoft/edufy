# P16.7 — итоговая проверка возобновлённого attempt 1

D02/D03/D04 исправлены у владельцев: ID/DTO порты Notifications, live recipient reader Identity, current parent visibility/due_at Journal. Digest + source partition flags + per-channel intent фиксируются атомарно. Сетевой ACK отдельно, стабильный ключ сохраняется при expired-claim retry. Parent intent не создаёт ранний carrier; текущие скрытие, спор и родство перепроверяются перед материализацией/отправкой. Legacy parent keys совместимы с replay; legacy prepared digest IDs преобразуются в однозначные full source keys и проходят те же текущие channel/policy gates. Crisis продолжает немедленную доставку.

## Команды и результаты

| Carrier | Before | After |
|---|---|---|
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Notifications` | exit 0, 29 tests / 129 assertions | exit 0, 42 tests / 208 assertions |
| `... tests/Feature/Notifications/DurableDeliveryTest.php` | новый carrier | exit 0, 12 / 72 (rollback, stale claim+stable ACK, retry/second recipient, real settings erased/former/platform, category disabled/eligible tail, parent24h/hide/dispute/kinship, legacy migration+replay и prepared digest) |
| `... tests/Feature/Notifications/DigestConcurrencyTest.php` | новый carrier | exit 0, 1 / 7; два настоящих PHP/PostgreSQL процесса, подтверждённый Lock barrier, один committed digest+intent |
| `... tests/Feature/Platform/Erasure tests/Feature/Clubs/Vetting/ClubVettingConcurrencyTest.php` | исходные регрессии сохранены | exit 0, 16 / 147 |
| `docker compose exec -T app vendor/bin/phpstan analyse --no-progress --error-format=json` | exit 1, 2003 file+message instances | exit 1, 1995; added 0, removed 8 |
| `docker compose exec -T app vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | exit 1; 116 violations / 79 uncovered | exit 1; 96 / 79; added 7, removed 27 diagnostic instances |
| `docker compose exec -T app vendor/bin/pint --test --format=json <explicit changed PHP paths>` | exit 0, saved tracked preimages | exit 0, 32 рабочих PHP-пути; список `owned-php-paths.json` |
| `bash scripts/check-carry-forward.sh` | история сохраняется | exit 0; MISSING 0 (156 carriers) |
| `git diff --check` | исходный diff сохранён | exit 0 |

Полные stdout/stderr и нормализованные before/after: `logs/`, `phpstan-delta.json`, `deptrac-delta.json`. Общий PHPStan/Deptrac НЕ объявлен GREEN. Новые семь Deptrac messages — существующее конфигурационное несовпадение разрешённых Notifications→Identity/Journal Contracts: `19_MODULE_MAP.md` объявляет эти зависимости, P16.7 прямо требует этих owner readers, но текущий ruleset Notifications их не включает. Минимальный fixture с тем же ruleset даёт ровно два таких violations и 0 uncovered: `diagnostic-fixture/`, `deptrac-minimal-fixture.log` (exit 1). Это не разрешение foreign writes. Evidence передано P16.10 для analyser diagnosis и P16.12 для contracts/DAG convergence; global zero остаётся P16.12/P16.13/P16.16. Настройки rules, allowlists, suppressions и baseline не изменены.

## DDL и изоляция

Всё выполнялось последовательно только в действующем Docker на фактической `edufy_test`, APP_ENV=testing, disk=testing, realpath `/var/www/html/storage/framework/testing`; config cache отсутствует, dev/private/public storage не пересекаются. Guarded `migrate:status` выполнен в начале; fixture и concurrency workers повторно проверяют фактическую БД/диск/realpath до mutation.

Новый additive migration 140000: guarded apply→rollback→apply с историческим delivered intent. `logs/ddl-fresh.log`, `logs/ddl-history.log`, `logs/ddl-results.json`: все восемь команд round-trip exit 0; historical ID, полный notification partition key, recipient, status, attempts=3 и driver_ack=`historical-ack` неизменны. Pending parent rollback отказ сохраняет незавершённую историю; historical duplicate parent rows сохраняются, active duplicate abandons вместо повторной доставки.

Независимый reviewer `/root/p16_7_review` перепроверил auth/DDL/concurrency seams, пять найденных Major исправлены; итог `independent-review.md`: новых доказанных Major/Blocker нет. DB тесты reviewer не запускал.

## Ownership и evidence anchors

Pre-resume HEAD `f375457`; полные исходные dirty diff/preimages сохранены в `preimages/resume-20260915/`, прежняя verification сохранена отдельно. `foreign-work-preservation.json`: 28 чужих dirty PHP/config paths побайтно не изменены; чужие Clubs/Platform/composer изменения не stage. Две заранее названные bounded compatibility repairs: один Clubs consumer mock на новый ID/DTO; одна запись существующего Notifications owner table в `19_MODULE_MAP.md`. Квалификация и exact rerun: `bounded-repair.json` / journal local-repair. P0–P6 и замороженный P16.7 spec не менялись.

Исходный пятиносительный snapshot сохранён как immutable `execution-inputs/`, receipt snapshot SHA и ancestor refs. Original open run identity сохранён, второй product start не добавлялся; current provider-attested resumed route receipt отдельно и в nonterminal observation. Исходный актуальный bundle закреплён commit `56c845e` перед product commit. Реальные digest-input collisions (DigestJob/ResolveRecipients/NotificationBus) требуют product→closure split. Runtime compiler не раскрывает brace/glob Files patterns; ограничение показано в `evidence-topology.json`, не скрыто. Product и closure bytes сверяются `product-anchor.json` / `closure-byte-identity.json`.

Промежуточные неуспешные проверки не названы acceptance: несовместимые старые User mocks (исправлены, exact Notifications rerun GREEN), первоначальный formatter под Docker www-data не имел права записи (повтор formatter под UID 1000 GREEN), parser старого Deptrac не понял PHP8.4 unparenthesized new (введена локальная переменная), standalone migrate после DatabaseMigrations teardown встретил существующую roles без записи migration (guarded migrate:fresh восстановил только edufy_test, затем round-trip GREEN). Раннее пересечение двух тестовых запусков прекращено; окончательные runs и DDL последовательно, результаты фиксируются после восстановления. Никаких dev/prod DDL или внешней доставки не выполнялось.

Ссылки на product/closure commits и digest receipt находятся в `execution-commits.json` и final delivery receipt. Scope P16.7 завершён; вся P16 ещё не завершена, phase audit не запускался.

Shared ownership boundary: journal/status/own-state содержат исходную чужую некоммиченную историю; terminal append и GREEN projections сохранены в live worktree и `live-closure-carriers/`, не stage целые общие файлы. Delivery receipt проверяет актуальные live digests. Подробнее `shared-ownership-boundary.md`.

Generated structural lint: before exit 1 (9 errors), after exit 1 (7 unchanged historical write-site omissions; P16.7 own errors 0). Zero new diagnostic; P16.7 stale bundle/state repaired by owner generators. See plan-lint-delta.json. Historical P0/P6/P16.1/P16.2/P16.8 not rewritten. Final delivery validates the live GREEN state and ready P7.3.

Исходный dirty.diff сохранён побайтно локально; committed dirty.diff.gz распаковывается в те же байты (dirty-diff-receipt.json). Literal unified-diff context whitespace не подрезался; raw snapshot не stage, обычный diff check не ослаблялся.
