# P2.2 — чистая установка и bootstrap

2026-09-24. `DatabaseSeeder` повторяемо ставит обязательную пару
`RU`/`RU-MOW`, settings, scope levels и AI definitions по стабильным ключам.
Повтор не перезаписывает операторскую активацию. `edufy:bootstrap` принимает
admin email, страну, регион, school key и credential file 0600; first admin,
school и audit создаются в одной транзакции под advisory lock. Identity
проверяет явный `admin.school.create` grant, SchoolOrg владеет созданием
школы, Government читает активную территорию. Orchestration находится в
App composition root, чтобы Platform не зависел от вертикальных модулей.

## Проверки

| Проверка | Результат |
|:--|:--|
| Fresh isolated `p2_install_a`: create, preflight, `migrate --force`, `db:seed --force` | Все exit 0. |
| `CleanInstallTest.php` на выделенном target | Свежий прогон: 5 tests, 34 assertions, exit 0. В совместном прогоне с P2.1 — 6 tests, 39 assertions, exit 0. |
| Fault после admin и после school | Оба command exit 1; admin, school и audit откатываются; retry завершается без дублей. |
| Повтор seed/bootstrap | Один admin, школа и audit; password hash и операторские settings сохраняются. |
| Credential file 0644, существующий не-admin, inactive/mismatched territory | Command exit 1; привилегии и школа не создаются. |
| Ministerial actor и admin с другим country context | SchoolOrg authorizer отвергает оба случая, школы нет. |
| `composer dump-autoload --no-dev --no-scripts`, проверка required seeder/command classes | Exit 0; dev autoload затем восстановлен. |
| Deptrac | Exit 0, 0 violations, 0 uncovered. |
| Scoped Pint и `git diff --check` | Exit 0. |

Точный локальный путь установки и secret-file команда находятся в
`docs/03_Dev/Installation.md`. Все созданные для P2.2 test targets удалены.

## Известные ограничения проверки

PHPStan остаётся с прежними 37 ошибками dynamic table ownership; новых
ошибок в изменённых файлах не обнаружено. В расширенном соседнем прогоне
16 тестов/97 assertions прошли, один существующий
`SchoolOrgSchemaTest.php` factory case упал из-за отсутствующего tenant
context. Файл теста не менялся; этот отдельный отказ не выдаётся за
успешный полный suite. Production rollout и release rehearsal остаются P7.
