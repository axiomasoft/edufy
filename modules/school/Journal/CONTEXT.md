# Journal — паспорт модуля

**Registry:** `Journal` · `journal` · `Journal\` · `modules/school/Journal/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Timetable`, `Contingent`, `AiCore`, `Files`

## Purpose

School journal and diary: lesson sessions, marks, attendance, homework, disputes,
behaviour notes and term-finalization workflows.

## Ubiquitous language

| Термин | Значение |
|:--|:--|
| Логическая оценка | Самостоятельный результат оценивания ученика. За один урок возможно несколько таких результатов. |
| Корень оценки | Первая запись логической оценки; её идентичность сохраняется при исправлениях. |
| Коррекция оценки | Исправление ранее внесённого результата без новой сдачи работы учеником. |
| Действующая оценка | Последняя неисправленная версия одной логической оценки. |
| Попытка сдачи | Отдельное выполнение учеником конкретного задания. Пересдача создаёт новую попытку. |
| Спор по оценке | Обращение ученика или его родителя для разбора выставленного результата. |

## Owner

`school` — school-core

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Mark corrections preserve the root of the logical mark.
- AI never writes a mark outside the Journal-owned workflow.
- School scope and membership are checked before every journal effect.

## Owned data

Owns `jrn_*` except Analytics-owned `jrn_parent_digest` and
`jrn_school_analytics_daily` and `jrn_school_fact_publications`; also owns
`lsn_assignments`. Journal retains its reporting source observations in
`jrn_reporting_source_observations`.

Таблицы (owns_tables карточки модуля): `jrn_reporting_source_observations`, `lsn_assignments`.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

- `school.parent_visibility.check`

## Published events

- `journal.absence.marked`
- `journal.behavior.recorded`
- `journal.dispute.resolved`
- `journal.homework.issued`
- `journal.homework.returned`
- `journal.lesson.amended`
- `journal.lesson.cancelled`
- `journal.mark.corrected`
- `journal.mark.published`

## Consumed contracts

- `ai.runs.decide` (`ai`): `Journal\Application\Ports\Ai\AgentRunCancellation::cancel`
- `ai.runs.decide` (`ai`): `Journal\Application\Ports\Ai\TaskConfirmation::confirm`
- `ai.runs.decide` (`ai`): `Journal\Application\Ports\Ai\TaskConfirmation::reject`
- `ai.runs.read` (`ai`): `Journal\Application\Ports\Ai\AgentTaskReader::isAttested`
- `ai.runs.read` (`ai`): `Journal\Application\Ports\Ai\AgentTaskReader::isAwaitingConfirmation`
- `ai.runs.read` (`ai`): `Journal\Application\Ports\Ai\AgentTaskReader::isCancellable`
- `ai.runs.read` (`ai`): `Journal\Application\Ports\Ai\AgentTaskReader::output`
- `ai.runs.read` (`ai`): `Journal\Application\Ports\Ai\AgentTaskReader::status`
- `ai.runs.request` (`ai`): `Journal\Application\Ports\Ai\AgentRunner::run`
- `files.archive_attachments.archive` (`files`): `Journal\Application\Ports\Files\ArchiveAttachments::archive`
- `files.archive_attachments.archive_file_if_archived` (`files`): `Journal\Application\Ports\Files\ArchiveAttachments::archiveFileIfArchived`
- `files.archive_attachments.release_expired` (`files`): `Journal\Application\Ports\Files\ArchiveAttachments::releaseExpired`
- `files.attach_file.attach` (`files`): `Journal\Application\Ports\Files\AttachFile::attach`
- `files.has_attachment.has_attachment` (`files`): `Journal\Application\Ports\Files\HasAttachment::hasAttachment`
- `identity.guardianship.read` (`identity`): `Journal\Application\Ports\Identity\ParentRelationshipReader::childrenAmong`
- `identity.guardianship.read` (`identity`): `Journal\Application\Ports\Identity\ParentRelationshipReader::linksParentToStudent`
- `identity.principal.resolve` (`identity`): `Journal\Application\Ports\Identity\CanonicalAccountResolver::historyIds`
- `platform.settings.snapshot_v2` (`platform`): `Journal\Application\Ports\Platform\SettingsPort::resolveMany`
<!-- /generated:contracts -->

**Зависимости.** Uses only registry-declared Contracts. AI homework checks go through AiCore ports;
attachments go through Files; effective scheduling comes from Timetable.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/school/Journal/src/Contracts/` exposes typed writers/readers for marks, attendance,
assignments, disputes, lesson sessions and school analytics.

**Точки входа.** `modules/school/Journal/src/JournalServiceProvider.php`, application writers/readers,
homework AI-check jobs and event handlers.

## Tests

Run `tools/bin/suite school Journal <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Journal --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: marks, attendance, homework submissions, annual/term statements, and `jrn_*` tenant/scope guards. Include consumer suites (`Analytics`, `Government`) when changing public Contracts or emitted events.

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28

### T.2 retained class/org_term session inventory

[Owning contract/revision/authority limits](../../../docs/03_Dev/design/28_JOURNAL_CLASS_TERM_SESSION_INVENTORY.md).
SchoolOrg local ClassTermSessionInventoryReader/DTO → Journal owning adapter/binding;
SchoolOrg ClassTermTeachingReader owns current structural group/teaching dependencies.
Separate AttendanceSessionReadAdmission defaults unavailable, independent of roster admission.
Actual native AttendanceReportSessionDrafts binds envelope only; inventory partial, no counts/closure.
Scoped commands: `tools/bin/suite school Journal unit --filter=ClassTermSessionInventoryTest`,
`tools/bin/suite school SchoolOrg unit --filter=AttendanceReportSessionTest`,
`tools/bin/suite school Journal application --filter='ClassTermSessionInventoryReaderTest|AttendanceReportSessionConsumerTest'`.
Positive SessionAdmissionFixture is explicit, not production report authority qualification.
