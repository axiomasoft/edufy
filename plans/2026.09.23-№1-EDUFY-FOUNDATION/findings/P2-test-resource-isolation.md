# P2.1 — изоляция тестовых ресурсов

2026-09-24. Один `TEST_RUN_ID` задаёт PostgreSQL БД
`edufy_<id>_test`, отдельный Laravel storage root и имена для stateful
cache/queue. `scripts/test-resource-run.sh` обслуживает create, preflight,
test, artisan и selective destroy. Guard проверяет после bootstrap
resolved DSN, `current_database()`, серверный адрес и порт, диски,
cache/session/queue/mail и внешние адаптеры. У каждой БД и storage root есть
маркер владельца; destroy отвергает чужой ресурс. Laravel `--parallel`
отклоняется до отдельной проверки process-token изоляции.

## Проверки

| Проверка | Результат |
|:--|:--|
| `make test-env-create TEST_RUN_ID=p2_isolation_a` и `TEST_RUN_ID=p2_isolation_a make test-preflight` | Оба exit 0; фактическая БД `edufy_p2_isolation_a_test` на `pgsql:5432`. |
| Guarded `migrate --force`, затем `migrate:status` | Оба exit 0. На пустой БД `migrate:status` ожидаемо возвращал nonzero до миграции. |
| `TEST_RUN_ID=p2_isolation_a make test ARGS="tests/Feature/Infrastructure/TestResourceIsolationTest.php"` | Exit 0; 1 test, 5 assertions. |
| `TEST_CACHE_MODE=database TEST_QUEUE_MODE=database` для того же теста | Exit 0; 1 test, 5 assertions. |
| `DB_URL` к неверной БД | `make test-preflight` exit 2 до DDL. |
| Неверный `DB_HOST` на прямом guard | Exit 1 до DDL. |
| `--parallel` | `make test` exit 2 до запуска теста. |
| Отдельный config-cache fixture (`python3 scripts/test-resource-negative-fixture.py`) | Exit 0; зафиксирован `CONFIG_CACHE_REJECTED child_exit=255` до DDL. |
| Два одновременных run ID с `probe write` | Оба exit 0; одинаковые file/cache/queue keys имеют разные run-scoped значения. |
| Destroy A, затем `probe read` B, затем destroy B | Все exit 0; B сохранил БД, файл, cache и job после удаления A. |

Точные команды и ограничения описаны в `docs/03_Dev/Test_Strategy.md` §4.
Созданные для проверки БД и каталоги A/B и финального прогона удалены через
собственный destroy. Dev/prod target не использовался.

## Граница доказательства

Доказаны два одновременных отдельных serial runs, включая database
cache/queue и selective cleanup. Laravel worker process tokens остаются
непроверенными, поэтому `--parallel` закрыт. Redis намеренно fail closed;
фактический Redis namespace и очистка не заявлены.
