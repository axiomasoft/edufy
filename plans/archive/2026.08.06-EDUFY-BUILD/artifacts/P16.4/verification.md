# P16.4 — verification

Дата проверки: 2026-09-15.

## Изменение

- Добавлена миграция `2026_09_15_100000_add_class_group_membership_history.php`:
  старый `UNIQUE(group_id, student_id)` заменён partial unique для открытого
  эпизода и PostgreSQL exclusion constraint по `daterange` для истории одной
  пары group/student.
- `ClassGroupMembershipEloquentWriter` берёт транзакционный advisory lock по
  `school/class/student/kind` до повторной проверки доступности. Contingent
  продолжает обращаться только через `ClassGroupMembershipWriter`.
- Добавлены регрессии возврата в ту же группу, запрета пересечений и гонки
  двух настоящих процессов в разных группах одного kind.

## Команды и результат

| Команда | Exit | Результат |
|:--|:--:|:--|
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` | 0 | Фактическая среда `testing`, БД `edufy_test`, isolated storage; исходное состояние доступно. |
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:rollback --path=Modules/SchoolOrg/database/migrations/2026_09_15_100000_add_class_group_membership_history.php --force` | 0 | Новый DDL откатан в `edufy_test`. |
| `docker compose exec -T app php scripts/run-test-artisan.php migrate --path=Modules/SchoolOrg/database/migrations/2026_09_15_100000_add_class_group_membership_history.php --force` | 0 | DDL повторно применён; migration status показывает batch 2. |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Contingent/Transitions tests/Feature/SchoolOrg/ClassGroupMembershipConcurrencyTest.php` | 0 | 73 passed, 285 assertions. Включает return history, interval exclusion и two-process lock barrier. |
| `docker compose exec -T app vendor/bin/pint --test --format=json <changed PHP paths>` | 0 | Изменённые PHP-файлы форматированы. |
| `git diff --check` | 0 | Whitespace errors отсутствуют. |
| `bash scripts/check-carry-forward.sh` | 0 | `MISSING 0`; чужой baseline документации остаётся видимым. |

## Диагностики

Полный PHPStan завершился с `file_errors: 1964`, `errors: 0`, exit 1; это
существующий проектный baseline. Deptrac с `--report-uncovered
--fail-on-uncovered` также завершился exit 1 на существующем baseline.
Новые migration-строки воспроизводят известный false positive
`edufy.tableOwnership.dynamic`: проектная DB-конвенция требует получать имя
таблицы из модели, и тот же безопасный паттерн используется в существующих
SchoolOrg migrations. Правила/allowlists/baselines не изменялись; строгая
сходимость и owner статанализа остаются P16.10/P16.12/P16.13/P16.16.

## Evidence digest

До изменения обязательные bundle inputs совпали с digest’ами P16.4:

- audit: `63c5ca76d3ed9cabc76c86c92d129ca2c61d2b3a8e4d8cbf008e784bb0a7d616`;
- package 1: `9a5165d57e0e1091cc083bb342d4b9bb25e2f42deada590ae53dde0257b6f7f7`;
- package 2: `c80f61b4fa16575c8268ab6cbefcd35fc0567ffca32dd7e536bca17e1f861989`;
- D245: `ecbf4f7602a1bd701c2f91490d1b4e58e0d9161af99cb2fd9915aac3aea0c782`.

Commit: scoped conventional commit `fix(schoolorg): preserve class group membership history`.
