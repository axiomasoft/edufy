# P5.1 — validation report

Дата: 2026-09-14

## Результат

`att_files` создан как единственный файловый контур. Реализованы tenancy-скоуп,
реестр морф-целей, deny-by-default для скана, сужающая видимость, hold/release и
проверка D46 для эпизода отсутствия. Зарегистрированы `jrn_submissions` и
`Journal\\Domain\\Models\\AbsenceEpisode`; `lsn_media` не создан.

## GREEN evidence

- `make test-preflight` — PostgreSQL test lane доступен (`DB_OK`).
- `make test-artisan ARGS='migrate --pretend'` — миграция `att_files` применима.
- Применённая миграция: `2026_09_14_050100_create_att_files_table` имеет статус `Ran`.
- `make test ARGS='--testsuite=Feature --filter=Files'` — 5 passed, 43 assertions:
  матрица 4 × 4 `scan_status` × `visibility`, публикация, registry, tenancy,
  hold/release и D46.
- `make test ARGS='--testsuite=Feature --filter=Attendance'` — 15 passed,
  61 assertions; после точечного восстановления test fixture он seed'ит canonical
  `set_`-definitions, необходимые для нового D46-read.
- `./vendor/bin/pint --test` по затронутому Files/Journal/test surface — passed.
- `git diff --check` — passed.
- `! rg -n 'lsn_media' Modules` — passed.
- Безопасный запрос к `edufy_test` подтвердил: `att_files` существует,
  `lsn_media` отсутствует, все 5 требуемых индексов присутствуют (`t|t|t`).
- `bash scripts/check-carry-forward.sh` — GREEN: ни один канонический файл не
  потерян.
- `bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD` — 0 ERROR, 2
  исторических WARN P0.

## Отклонение

`make test-artisan ARGS='db:show --counts'` корректно отклонён существующей
`TenantSqlGuard`: команда исполняет raw-запросы к school-scoped таблицам вне
tenant context. Ослаблять guard или добавлять исключение в `Platform` вне scope
P5.1 небезопасно. Эквивалентная проверка структуры выполнена read-only запросом
к изолированной `edufy_test`; дальнейшее исправление UX этой platform-команды
принадлежит отдельному Platform item.
