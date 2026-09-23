# P3.3 — доказательства завершения

Дата: 2026-09-13. Владелец согласовал D241: канонический `delivery_mode`,
`planned_teacher_id?`, `room_id?`; `conducted_by` — только факт P4.

Создана ровно одна таблица Journal — `jrn_class_sessions`. Собственные порты/DTO
Timetable проходят через Journal adapter и собственный Journal writer.
Материализация сериализована по школе/дате PostgreSQL advisory lock; writer
блокирует существующие и снимаемые planned-строки. Неплановые строки остаются
неизменными. Изменение сессий и outbox атомарны; аудит содержит окно и счётчики.
Источники SchoolOrg читаются через Contracts, с ограниченными пачками сетки,
преподаваний, групп, классов и ссылок слота/кабинета.

| Проверка | Результат | Доказательство |
|:--|:--|:--|
| Preflight PostgreSQL, фактическая `edufy_test`, testing storage | GREEN | preflight.log, concurrency.log; guard в standalone proof |
| Fresh migration; rollback последней миграции и apply | GREEN | migrate.log, rollback.log, reapply.log |
| Полный `make test` на PostgreSQL | 113 passed / 876 assertions | full.log |
| 25 сценариев материализации | GREEN в полном прогоне | full.log, tests/Feature/Timetable/Materialization/MaterializationTest.php |
| Два независимых соединения у реального барьера | GREEN: created=1, skipped=1; сессий=1, событий=1 | concurrency.log, standalone concurrency.php |
| Container: собственный Timetable writer → Journal adapter | GREEN | writer_adapter в concurrency.log |
| Deptrac по новым/изменённым классам P3.3 | GREEN: 0 violations, 0 skipped | deptrac-own.log; deptrac-own.yaml |
| Запрещённый Timetable/Application → Journal/Domain импорт | Ожидаемый RED: 1 violation; временный probe удалён | deptrac-negative.log |
| Ночная задача 02:00 | GREEN | schedule.log (`schedule:list`) |
| Carry-forward | GREEN: MISSING=0 | carry-forward.log |
| Pint по 32 изменённым PHP-файлам | GREEN | pint-test.log |
| Plan-lint и сгенерированные carriers | GREEN: 0 ошибок; 2 исторических предупреждения P0 | plan-lint.log |

Первый идемпотентный прогон реального окна создал 1 строку; повторный создал 0,
пропустил 1. Снапшоты включают все поля и timestamps. Проверены held и cancelled,
holiday/vacation против явной отмены, study_moved на субботе, перенос без исходной
строки, добавление вне сетки с NULL period, замещающий учитель/кабинет без факта,
календарные исключения класса/параллели и родительского класса подгруппы,
quarantine/distance/exam, ISO/term_relative, потоковый XOR, school timezone/horizon,
снятие устаревшего плана, rollback outbox, jobs A→B без утечки контекста и чужой
слот. Source-range recalculation ставит в очередь зависимую цель переноса.

## Независимое ревью

Агент `p33_review` выполнил отдельное ограниченное чтение схемы, writer,
календаря, переносов и jobs; продукт не редактировал, runtime tests не запускал.
Замечания исправлены: календарь родительского класса подгруппы; active-флаги
класса и группы; постановка цели переноса при правке исходного дня; timeout=80
при database retry_after=90 (последнее исправление проверено исполнителем).
Остальных блокирующих дефектов сериализации, сохранности фактов, tenancy и
атомарности outbox reviewer не обнаружил.

## Видимый baseline и границы

Полный Deptrac остаётся RED с **9 прежними нарушениями** в трёх неизменённых
классах P3.1/P3.2: Timetable/Application/TimetableWriter (2 доступа SchoolOrg),
Timetable/Domain/Models/TimetableEntry (1 доступ SchoolOrg),
Timetable/Contracts/TimetableWriter (6 ссылок на собственные domain models).
Их файлы byte-identical HEAD; полный результат сохранён в deptrac.log.
Scoped-конфиг исключает только эти три файла; production ruleset не разрешает
Timetable→Journal, отрицательный probe проверяет именно Timetable Application.
Гейт уточнён явно в ТЗ по правилу lifecycle foreign-baseline; обходов для нового
кода и skip-списков зависимостей не добавлено. Исправление предшественников
не входит в эту поставку.

`term_relative` для межклассового потока без определимой параллели останавливает
прогон исключением H.9; произвольный период не выбирается. Нужна отдельная
продуктовая дельта, если такой режим требуется для потока. Это не блокирует ISO.
Физическое удаление сетки с историческими сессиями запрещено каноническим FK
RESTRICT; поддерживаемое снятие расписания — сокращение valid_to, проверенное
тестом. Проведение урока и прочие таблицы jrn_* остаются контрактом P4.

Исходные чужие изменения рабочего дерева не включаются в коммит P3.3.
