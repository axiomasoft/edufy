# P1 — Инвариант-реестр EDUFY-SCHOOL (enforcement-справочник)

> RAG-выжимка из канона волны EDUFY-2 (plan-design 2026-07-12, Fable/high).
> Источники: `~/Vaults/Brain/plans/EDUFY-2/root/delta-schema-v2.md` §2 (инв. 74–96),
> `~/projects/edufy/docs/03_Dev/Database_Schema (Edufy).md` §5 enforcement-реестр +
> §3.16 (idt_*) + §3.15 (org_club*) + §6 backfill + §4 enum-реестр.
> Цель: исполнитель P1 пишет инвариант-тесты первым слоем (D10) без реконструкции контекста.
> Дельты/инварианты вне EDUFY-SCHOOL (80–84 министерство, 97–102 маркетплейс) — НЕ здесь.

## 1. Инварианты 74–79 — multi-school identity (DP-09)

| Инв | Суть | Enforcement | Тип |
|:--|:--|:--|:--|
| 74 | Multi-school — легальное состояние; школьный контекст всегда извне, не «первым членством» | резолвер контекста берёт явный параметр запроса/сессии, НЕ «первое активное членство» | сервис |
| 75 | ≤1 активного класс-enrollment per (student, school); разные школы не ограничены | `idt_student_enrollments(student_id, school_id) WHERE is_active=true` | **partial unique** |
| 76 | `idt_student_profiles.school_id/region_id/grade` — легаси-денорм, истина в enrollments | линтер deprecated-полей: запрет чтения вне legacy/backfill-кода | статич. анализ |
| 77 | Карта знаний/AI-профиль — person-level; кросс-школьно виден только агрегат | агрегатор скоупирует вывод суммарным агрегатом в рамках консентов | сервис (не W1) |
| 78 | Платящий контекст `ai_tasks` — ровно один | XOR: ровно одно из полей платящего контекста заполнено | schema-тест (W7, не W1) |
| 79 | `jrn_parent_digest` — строка per (родитель, ребёнок, школьный контекст) | функц. unique `(parent_id, student_id, COALESCE(school_id,''))` | **функц. unique** (W9) |

## 2. Инварианты 91–96 — двухзерновое членство (DP-12) — ЯДРО W1

Таблицы: `idt_school_enrollments` (школьное зерно, №11), `idt_student_enrollments` (as-is класс-зерно, +left_reason №22), `idt_student_transfers` (координатор, №12), `idt_enrollment_leaves` (эпизод, №13).

| Инв | Суть | Enforcement | Тип |
|:--|:--|:--|:--|
| 91 | Класс-членство ⊂ школьное членство | каждая активная `idt_student_enrollments` имеет `school_id`, равный `school_id` активной `idt_school_enrollments` того же студента | **кросс-табличный schema-тест** |
| 92 | Школьный эпизод close+open; ≤1 active/academic_leave per (student, school) | `idt_school_enrollments(student_id, school_id) WHERE status IN ('active','academic_leave')` | **partial unique** |
| 93 | Академразрыв — состояние, не выход: школьная строка живёт, класс-строки закрываются | сервис: переход в `academic_leave` НЕ закрывает школьную строку, закрывает класс-строки в той же операции | сервис |
| 94 | Перевод управляет только будущим; матрица судеб DP-12 §2.3 исчерпывающа | `idt_student_transfers` не мутирует прошлые enrollment-строки, только открывает будущие | сервис |
| 95 | Координатор ≠ членство: факты членства несут только enrollment-строки | членство создаётся ТОЛЬКО enrollment-сервисом; координатор не имеет write-пути к enrollment-таблицам кроме `from/to_enrollment_id` | schema-тест |
| 96 | Непрерывность enrollment — вывод из смежности строк, не флаг | вычисляемое свойство сервиса чтения (смежность дат), НЕ колонка | сервис |

## 3. Инварианты 85–90 — секции org_club* (DP-11) — WD-2 (P6)

| Инв | Суть | Enforcement | Тип |
|:--|:--|:--|:--|
| 85 | Членство секции close+open; единственность активного | `org_club_members(club_id, student_id) WHERE is_active=true` | **partial unique** |
| 86 | Активация членства несовершеннолетнего — родительский гейт | сервис проверяет `set_values(clubs.enrollment_parent_approval)` (default true) до `status→active` | сервис |
| 87 | Права руководителя порождаются членством `org_club_staff` | право резолвится через активную строку, отдельного гранта нет | сервис |
| 88 | Материализация занятий — паттерн `jrn_class_sessions` (инв. 15/16) | тот же идемпотентный паттерн материализации | сервис |
| 89 | Секция ↔ соц-фасад — раздельные контуры (`sockit_group_ref` — ссылка) | линтер периметра: запрет FK/embed к SocKit-таблицам из кода секций | линтер |
| 90 | Секция ≠ подгруппа ≠ соц-сообщество; `org_clubs` не маппится на Ed-Fi Section | линтер: `org_clubs` исключена из маппинг-таблицы §7 | линтер/grep |

## 4. D12 — partial-unique вердикты (точный предикат)

| Инв | Таблица | Индекс |
|:--|:--|:--|
| 75 | `idt_student_enrollments` | `unique(student_id, school_id) WHERE is_active=true` |
| 92 | `idt_school_enrollments` | `unique(student_id, school_id) WHERE status IN ('active','academic_leave')` |
| 85 | `org_club_members` | `unique(club_id, student_id) WHERE is_active=true` |

Ключ: 75/85 фильтруют по `is_active=true`, 92 — по `status IN ('active','academic_leave')` (строка в академотпуске остаётся под ограничением единственности). Тот же предикат 92 переиспользуется backfill'ом как count-проверка согласованности зёрен. Индексы — реальная миграция (Postgres partial index), НЕ чисто сервисная проверка (гонки параллельных INSERT).

## 5. D11 — backfill idt_school_enrollments

Одноразовый сервисный скрипт (НЕ приложение, НЕ ручные INSERT). Правила:
- **Активные:** для каждого `student_id` с `idt_student_enrollments(is_active=true)` школа = `org_classes.school_id` его `class_id`; создать одну `idt_school_enrollments(status=active, entry_basis=initial, education_form=full_time, enrolled_at=<дата первой известной активной class-строки>)`.
- **Исторические:** ученики без активной, но с исторической class-строкой → `status=left, exit_basis=unknown, left_at=<left_at последней class-строки>`.
- **Маркер:** `entry_order_ref='backfill:<ISO-дата запуска>'` (единственное текстовое поле-носитель; новой колонки НЕ вводить).
- **НЕ восстановимо (легально):** реальный `entry_basis` (ставим консервативный `initial`); `education_form≠full_time` (default-допущение, НЕ факт); точная дата подачи документов.
- **НЕ для гос-сертификации:** backfill-строки и производные за периоды ДО выката не источник для гос-отчётности (ОО-1). С даты выката все новые строки точные (инв. 92 enforced).
- **Постусловие (проверка инв. 91):** для КАЖДОГО студента с активной class-строкой ровно ОДНА `idt_school_enrollments(status IN ('active','academic_leave'))`.
- Backfill запускается ДО первого доменного зачисления после выката.

## 6. D13 — статус финализации enum (гейт провизорных)

| Enum | Значения | Статус |
|:--|:--|:--|
| `SchoolEnrollmentStatus` | active, academic_leave, left | **финал** — мигрировать можно |
| `EnrollmentEntryBasis` | initial, transfer_in, re_enrollment | **финал** |
| `EnrollmentExitBasis` | transfer, graduation, parent_decision, family_education, unknown, other, school_decision | **финал, additive-расширяем** — НЕ хардкодить как закрытый список |
| `ClassEnrollmentLeftReason` | year_end, class_transfer, school_transfer, academic_leave, withdrawal, attestation_end, graduation, form_change | **финал** |
| `StudentTransferStatus` | draft, pending_donor, pending_recipient, approved, completed, cancelled | **финал (FSM-02, P3)** — кодировать можно |
| `EducationForm` | full_time, part_time, distance, family, self_education | **значения финал; юр-компонента провизорна** — миграция ОК, юр-валидацию формы (документы/поля) НЕ хардкодить до юр-пакета |
| `ClubMemberStatus` | pending, active, left, rejected, removed | **финал** |

## 7. Дельты — имена таблиц/колонок (scope W1/WD-1/WD-2)

| № | Таблица/колонка | Что |
|:--|:--|:--|
| 5 | `org_clubs` | `school_id?` (NULL=внешкольная), `club_kind`, `sockit_group_ref str(40)?`, `capacity?`, `is_paid=false`, `is_active` |
| 6 | `org_club_staff` | `club_id`, `user_id`, `role=leader(leader/assistant)`, `is_active` |
| 7 | `org_club_members` | `club_id`, `student_id`, `school_id?`, `status=pending`, `is_active`, `created_by`, `reason?`; БЕЗ unique(club_id,student_id) |
| 8 | `org_club_schedules` | `club_id`, `weekday(1-7)`, `starts_at/ends_at time`, `room_id?`/`place?`, `valid_from/to` |
| 9 | `org_club_sessions` | `club_id`, `schedule_id?`, `date`, `starts_at/ends_at`, `status=planned`, `conducted_by?`; unique(club_id,date,starts_at) |
| 10 | `org_club_attendance` | `session_id`, `student_id`, `status(present/absent/late/excused)`, `marked_by`; unique(session_id,student_id) |
| 11 | `idt_school_enrollments` | `student_id`, `school_id`, `status=active`, `education_form=full_time`, `entry_basis=initial`, `entry/exit_order_ref?`, `enrolled_at`, `exit_basis?`, `left_at?`, `is_active`; БЕЗ unique(student_id,school_id) |
| 12 | `idt_student_transfers` | `from/to_school_id?`, `from/to_enrollment_id?`, `status=draft`, `initiated_by`, `agreed_exit_date?/exit_order_ref?/resolution_note?`; членств не порождает |
| 13 | `idt_enrollment_leaves` | `enrollment_id`, `starts_at`, `planned_until?`, `ended_at?`, `reason?`, `created_by` (append-only) |
| 20 | `idt_student_profiles` | БЕЗ новых колонок; `school_id/region_id/grade` → deprecated-направление (инв. 76) |
| 22 | `idt_student_enrollments` | `+left_reason str(30)?` (провизорный enum; NULL=закрыто до ввода) |
| 23 | `set_definitions` seed | 5 ключей `clubs.*` school-уровня: `student_self_enroll=false`, `enrollment_parent_approval=true`, `soc_facade_auto_create=false`, `follow_school_calendar=true`, `lesson_overlap_check_mode enum(enforce/warn/off)=warn` |

## 8. set_ резолвер — механика (Platform, P0.3)

- Каскад: `user → class → school → platform default`. Override-by-precedence: идём от специфичного допустимого уровня к общему, на первом найденном override **останавливаемся** (НЕ merge значений).
- Ключ объявляет `scope_levels` (напр. `["school","class"]`) — уровни вне списка пропускаются всегда.
- Реестр — `set_definitions` (`scope_levels`, `default_value`, `constraints.enum`, опц. `constraints.platform_minimum`). Значения — `set_values` с `uuidMorphs(scope)` (org_classes/org_schools/users). `set_values` — mutable (INSERT/UPDATE), НЕ append-only.
- Инв. 8/11 (platform_minimum): применяется ТОЛЬКО к ключам с заданным `constraints.platform_minimum` (упорядоченные safety-переключатели); неупорядоченные — школа свободно выбирает из enum.

## 9. Согласия idt_consents — append-only (Identity, P1.3)

- Отзыв/выдача = **INSERT** новой строки `(student_id, type, granted, granted_at=now, policy_version, seq=+1)`, никогда UPDATE. «Текущее» = `ORDER BY granted_at DESC, seq DESC LIMIT 1` в группе ключа.
- `revoked_at` на строке — **легаси, новый код не пишет и не читает**; истина — факт INSERT (инв. 10).
- Дельта D-A: `+school_id uuid?` → school-scoped типы (messaging/social_participation/media_publication/ai_behavior_analysis/ai_parent_summary) группируются `(student_id, type, school_id)`; платформенные (pd_processing/voice_processing/camera_*/marketing) — `school_id=NULL`, группа `(student_id, type)`.
- **OQ-3** (конфликт нескольких законных представителей): группировка по `(student_id, type[, school_id])` НЕ различает, какой из `idt_parent_links.parent_id` дал последнее согласие → **last-writer-wins** (последний действующий родитель перекрывает); `is_primary` не влияет. Юр-решение (кто вправе отзывать при спорной опеке) — юр-пакет J5, open-questions OQ-3.
- **OQ-4 кросс-заметка**: append-only модель технически поддерживает переключение «кто пишет строку» (родитель → сам несовершеннолетний по достижении порога) БЕЗ изменения схемы; само число (юр-порог) — юр-пакет J6, enforcement в Identity; DM age-gate 13+ — у EDUFY-COMMS (Messenger).
