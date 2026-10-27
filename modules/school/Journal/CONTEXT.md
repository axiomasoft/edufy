# Journal — паспорт модуля

**Registry:** `Journal` · `journal` · `Journal\` · `modules/school/Journal/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Timetable`, `Contingent`, `AiCore`, `Files`

## Назначение

School journal and diary: lesson sessions, marks, attendance, homework, disputes,
behaviour notes and term-finalization workflows.

## Термины

| Термин | Значение |
|:--|:--|
| Логическая оценка | Самостоятельный результат оценивания ученика. За один урок возможно несколько таких результатов. |
| Корень оценки | Первая запись логической оценки; её идентичность сохраняется при исправлениях. |
| Коррекция оценки | Исправление ранее внесённого результата без новой сдачи работы учеником. |
| Действующая оценка | Последняя неисправленная версия одной логической оценки. |
| Попытка сдачи | Отдельное выполнение учеником конкретного задания. Пересдача создаёт новую попытку. |
| Спор по оценке | Обращение ученика или его родителя для разбора выставленного результата. |

## Данные

Owns `jrn_*` except Analytics-owned `jrn_parent_digest` and
`jrn_school_analytics_daily` and `jrn_school_fact_publications`; also owns
`lsn_assignments`. Journal retains its reporting source observations in
`jrn_reporting_source_observations`.

## Публичные порты

`modules/school/Journal/src/Contracts/` exposes typed writers/readers for marks, attendance,
assignments, disputes, lesson sessions and school analytics.

## Зависимости

Uses only registry-declared Contracts. AI homework checks go through AiCore ports;
attachments go through Files; effective scheduling comes from Timetable.

## Инварианты

- Mark corrections preserve the root of the logical mark.
- AI never writes a mark outside the Journal-owned workflow.
- School scope and membership are checked before every journal effect.

## Точки входа

`modules/school/Journal/src/JournalServiceProvider.php`, application writers/readers,
homework AI-check jobs and event handlers.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Journal`; use
`INCLUDE_CONSUMERS=1` when changing its public Contracts or emitted events.
