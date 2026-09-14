# P4.6 — инвариантный слой Journal: отчёт проверки

## Результат области P4.6

- `make test-preflight`: GREEN; PostgreSQL `edufy_test` доступна.
- Целевой набор Journal: **11 passed / 33 assertions**, включая `Inv1`, `Inv7`,
  `Inv19`–`Inv24`; все выполняются на PostgreSQL.
- Три отдельные гонки: GREEN. Для коррекции оценки ровно один worker создал
  коррекцию, для финализации периода — один finalized и один rejected, для
  отсутствия доказаны сценарии `confirm/confirm` и `confirm/manual`.
- `vendor/bin/pint` и `git diff --check`: GREEN.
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

## Нештатный общий прогон

`make test ARGS="--testsuite=Feature --filter=Inv"` не является зелёным:
**16 passed / 51 assertions, 6 failed**. Все шесть failures принадлежат
`Tests\\Feature\\Timetable` (`TimetableWriterTest`, Inv13, две Inv14,
`RoomOverlapModeTest`, `LessonChangeOverlapTest`) и одинаково прекращаются в
`TimetableWriter` до собственной проверки с `Изменение сетки задним числом
запрещено.` Это не путь Journal и не затронутая P4.6 область; правка
date-fixtures Timetable не входит в данный item.

Поэтому P4.6 **не закрыт** этой попыткой: целевые доказательства зелёные, но
обязательный широкий carrier требует отдельного решения по внешнему
date-dependent Timetable-сбою или его устранения в соответствующей области.
