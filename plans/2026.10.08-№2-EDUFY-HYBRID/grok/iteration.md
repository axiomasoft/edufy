# A3.2 — LOGIN-роли, grants, maintenance
iteration: A3.2  base: 6570885d94ba0458800227dc6e692cae1613a75e  head: (commit A3.2, см. status.json iterations["A3.2"] / git log)  status: ready_for_review
previous: A3.1 ready_for_review (head 6570885d записан в status.json). A2.5 gate по-прежнему отложен владельцем (DEVIATION).
paths:
  tools/bin/db (provision ролей/схем/default privileges/REVOKE/caps, migrate + grants, grants, maintenance, matrix, roles, verify V6);
  tools/tests/db-clean-install.sh (C7 матрица + 3 негатива, C8 maintenance-only DDL, C9 hygiene, V6 негатив; пароли генерируются в памяти),
  tools/tests/db-connection-hygiene.php; .github/workflows/tests.yml (db-clean-install без статических паролей);
  packages/runtime/{src/Database/ConnectionHygiene.php, src/RuntimeServiceProvider.php (JobProcessing), tests/RuntimeTest.php};
  modules/school/Journal/database/migrations/2026_10_09_000100_bind_statement_purge_to_maintenance_role.php;
  modules/ai/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php (поиск партиций только в своей схеме);
  architecture/manifests/capabilities.json + apps/ai/bootstrap/catalog (ai:ensure-partitions available, maintenance-only);
  architecture/ledger/{hybrid-progress.json (runtime_links.a3_2), test-migration.json (a3_2)}; grok/{iteration.md,results/A3.2.json}; status.json; handoff.md
roles: на схему <s>: <s>_owner NOLOGIN (владелец схемы и всех объектов), <s>_migrator и <s>_maintenance LOGIN limit 1 (member owner, SET only,
  session role = owner), <s>_runtime LOGIN limit = сумма caps процессов (resource-budgets), ни в одной роли; integration_owner (схема integration пустая).
  57 ролей, 42 LOGIN, caps 96 ≤ 121 ≤ 150. Все NOSUPERUSER/NOCREATEDB/NOCREATEROLE/NOINHERIT/NOREPLICATION/NOBYPASSRLS. Секреты — EDUFY_DB_PASSWORD_<ROLE> из env запуска.
ledger: runtime_links.a3_2 — data-DDL-aicore-aicore local (maintenance); data-DDL-platform-platform, -aicore-platform, -notifications-platform pending:B4.1
  (PostgreSQL запрещает); data-DDL-billing-billing blocked (команда требует platform-контекст); K1 pending:B2.2, K2 ×3 pending:B3.2 (заглушки без доступа);
  новая связь a32-journal-statement-purge-actor local. test-migration a3_2.
checks (TEST_RUN_ID a32_1791551530; disposable pgvector/pgvector:pg16, tmpfs):
| команда | exit | counts |
|---|---|---|
| tools/tests/db-clean-install.sh (final) | 0 | 36/36 (C1–C9, 8 негативов) |
| tools/bin/db matrix (реальные LOGIN) | 0 | 824 checks, 0 miss |
| matrix с прежним purge-триггером (негатив) | 1 | 1 miss: actor — runtime удалял финализированную ведомость через SET LOCAL |
| db-connection-hygiene.php (school_runtime) | 0 | 7/7 |
| packages/runtime phpunit | 0 | 11 tests |
| phpunit Boot ×15 / isolation ×15 + gate | 0 | 15/15 / 15/15 |
| workspace check / manifest --check / negatives | 0 | OK / no changes / 15 pass |
| install-rerun.sh (host) | 0 | 18/18 |
| php -l + pint | 0 | 0 ошибок |
not_run: GitHub Actions; образы (изменён только listener в packages/runtime; Boot/isolation покрывают); module test suites (A4.1); dev compose/dev DB
  (не трогались); отдельные http/worker LOGIN роли (не потребовались).
blocked: billing:ledger:backfill-seq — требует platform-контекст, который ни один CLI-путь не задаёт; capability остаётся unavailable.
decisions_needed: A3.2-1…7 (results/A3.2.json): имена ролей от схемы/кластер на окружение; maintenance-процесс (retention platform, purge journal,
  партиции ai, backfill billing); один runtime LOGIN на сервис и migrator limit 1 ×14; источник production-секретов; max_connections=150 в деплое;
  перевод существующих инсталляций (с A3.1-7); RESET ALL перед каждым job. Плюс открытые A3.1-1…8, A2.5-1…7, A2.4-1…5, A2.3-1…8, A2.1-1…4.
rollback: git revert <A3.2 commit>; только disposable БД. Локально rm -rf storage/hybrid/A3.2.
next: A4.1
