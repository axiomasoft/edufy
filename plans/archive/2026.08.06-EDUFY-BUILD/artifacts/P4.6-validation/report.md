# P4.6 — инвариантный слой Journal: отчёт проверки

## Результат области P4.6

- `make test-preflight`: GREEN; PostgreSQL `edufy_test` доступна.
- Целевой набор Journal: **11 passed / 33 assertions**, включая `Inv1`, `Inv7`,
  `Inv19`–`Inv24`; все выполняются на PostgreSQL.
- Три отдельные гонки: GREEN. Для коррекции оценки ровно один worker создал
  коррекцию, для финализации периода — один finalized и один rejected, для
  отсутствия доказаны сценарии `confirm/confirm` и `confirm/manual`.
- `vendor/bin/pint` и `git diff --check`: GREEN.
- `make test ARGS="--testsuite=Feature --filter=Inv"`: GREEN, **22 passed /
  63 assertions**.
- `bash scripts/check-carry-forward.sh`: GREEN, `MISSING 0`.

## Детекторы и отрицательные пробы

| Инвариант | Механизм и проверка | Негативная проба |
|---|---|---|
| Inv19 | `CorrectionChainBranchDetector`; `JournalDetectorsTest` | В транзакции физически снят unique-index `jrn_marks_corrects_mark_uniq`, созданы две коррекции одного корня; детектор вернул только этот корень, а независимую оценку не вернул. |
| Inv20 | `AiConfirmedMarkDetector`; `JournalDetectorsTest` | События модели обойдены, вставлена `ai_confirmed` строка; детектор её вернул. До P8 нет контура `ai_tasks`, поэтому любая такая строка считается недоказуемой, а не «подтверждённой». |
| Inv22 | `MarkScaleMismatchDetector` и `TermMarkCalculator`; `JournalDetectorsTest` | Вставлена строка со шкалой, отличной от шкалы преподавания; детектор её вернул. Проверены numeric_5, percent, pass_fail и блокировка немаппируемой letter-шкалы. |
| Inv24 | `FinalizedTermInputDriftDetector`; `JournalDetectorsTest` | После ручной финализации добавлена новая входная оценка; детектор вернул финальную строку как drift, без изменения финального результата. |
| Inv7 | `AttendanceEpisodeDriftDetector`; `JournalDetectorsTest` | После применения эпизода дата attendance-строки физически сдвинута за его границу; детектор вернул строку. |
| Inv1 / Inv21 | `WriteFacadeContractTest` | В доменный файл временно добавлена `Mark::query()->create([])`; контракт-тест покраснел с путём файла. Проба удалена, повторный тест зелёный. |
| Inv21 / Inv23 / Inv24 | `FinalizeTermActionTest`, `ActiveTeachingsQueryTest` | Проверены явное human-confirmation, перенос между классами и членство в учебной группе; финализированный период не пересчитывается автоматически. |

Итого: **5 из 5 детекторов** вернули нарушителя на намеренно испорченном
срезе БД. Контрактная отрицательная проба: **1 из 1** выполнена физическим
добавлением запрещённой прямой записи и дала RED до удаления пробы.

## Регрессия широкого carrier

Первый широкий запуск обнаружил шесть Timetable-тестов с устаревшим жёстким
`valid_from=2026-09-13`: 14 сентября 2026 года они корректно попадали под
доменный запрет ретроактивной смены сетки, не достигая собственных assertions.
Общие test-fixtures теперь используют дату текущего тестового дня. Запрет в
`TimetableWriter` не менялся. Узкий регрессионный набор: **12 passed / 26
assertions**; повторный широкий carrier: **22 passed / 63 assertions**.
