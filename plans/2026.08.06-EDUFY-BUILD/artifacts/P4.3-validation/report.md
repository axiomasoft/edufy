# P4.3 validation report

Safety Report: term-mark finalization and group-membership history

Изменено структурно:

- В `org_class_group_members` добавлены интервал членства (`joined_at`, `left_at`) и индекс перекрытия; миграция заполняет `joined_at` из времени создания и обратима.
- Запрос преподаваний учитывает историю класса и интервал учебной группы, включая переход ученика внутри периода.
- Journal рассчитывает и финализирует итоговую оценку только по явному действию человека, создаёт `н/а` при отсутствии входов и публикует `journal.term.finalized` через outbox.

Прогнано:

- `make test-preflight` — OK, PostgreSQL `edufy_test` доступна.
- `make test ARGS="--testsuite=Feature --filter=TermMark"` — 5 passed, 18 assertions.
- `make test ARGS="--testsuite=Unit --filter=TermMarkCalculator"` — 3 passed, 19 assertions.
- `./vendor/bin/pint --test <P4.3 + SchoolOrg scope>` — OK.
- `bash scripts/check-carry-forward.sh` — GREEN, MISSING 0.
- PHPStan с `--memory-limit=1G` — строгий общий конфиг выявляет 1,600 накопленных ошибок вне P4.3; в принятом контуре 107 сообщений, преимущественно отсутствующие типы существующих Eloquent-моделей/коллекций. Baseline, ignore и ослабление правил не добавлялись.

Риски / не покрыто:

- Миграция требует стандартного контроля применения на staging перед production-данными.
- Полный репозиторный PHPStan остаётся отдельной задачей типизации моделей и исторических миграций.

Контроль / follow-up:

- На staging проверить backfill `joined_at` и план использования нового индекса на данных школы.
- Для общего PHPStan завести отдельный пункт: исправлять модельные типы и table-ownership без baseline.

Откат: `git revert ed55e8d` и `git revert fd9537b`; до данных production миграция также имеет `down()` для удаления индекса и столбцов.
