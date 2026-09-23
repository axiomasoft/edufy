---
plan: 2026.08.06-EDUFY-BUILD
phase: P4
layer: 1 (findings — сырьё)
kind: recon-канона (READ-ONLY)
date: 2026-08-06
actor: issue-planner/frontier (opus/high), без субагента
sources:
  - "docs/03_Dev/Database_Schema (Edufy).md" §2, §3.3, §3.8, §3.10, §3.12, §4, §5, §6
  - "plans/EDUFY-2/root/10_design/domains/DP-03_journal.md" (полный проход)
  - "plans/EDUFY-2/root/10_design/19_MODULE_MAP.md" (владение jrn_/lsn_assignments)
  - "plans/EDUFY-2/root/10_design/07_AI_AGENTS_REGISTRY.md", "10_AI_DATA_CONTRACT.md", "domains/DP-06_ai-agents.md"
  - "plans/2026.08.06-EDUFY-BUILD/findings/canon-revision-audit.md" (тела F-2/F-11/F-14/F-32/F-38/F-43)
---

# P4 — разведка канона волны W3 (журнал `jrn_` + ДЗ-поток)

> **Статус фактов.** Всё в §A–§G — дословные факты репозитория на дереве 2026-08-06
> (`RAG:— (repo-grounded: <файл>)`), не пересказ. §H — расхождения канона, найденные
> сверкой; каждое несёт вердикт-кандидат, но САМ канон этой разведкой не правится (D5).
> Канон физически лежит в `plans/EDUFY-2/root/10_design/**` до исполнения P0.1
> (после синка те же файлы — `docs/03_Dev/design/**`); БД-спека уже в `docs/03_Dev/`.

## A. Состав волны W3 по канону

`docs/03_Dev/Database_Schema (Edufy).md` §6, строка волны — дословно:

> `W3 | jrn_ (scales/categories/class_sessions/marks/attendance/behavior/submissions) +
> additive lsn_assignments + **`jrn_mark_disputes`** (DP-03 D-2, §3.3, FK → `jrn_marks` —
> создаётся в этой же волне после marks) | W1–W2`

Топологическая проверка §6 (P4.2 волны EDUFY-2): `jrn_mark_disputes → jrn_marks + org_schools`
(та же волна W3 / W1) ✅.

**Владение (карта модулей `19_MODULE_MAP.md` §1, дословно):**

> `Journal` | журнал/дневник: уроки-сессии, оценки/шкалы/итоговые, посещаемость, поведение,
> ДЗ-поток, споры по оценке | M3 | `jrn_*` (ИСКЛЮЧЕНИЯ: `jrn_parent_digest`,
> `jrn_school_analytics_daily` → Analytics), **`lsn_assignments` (as-is ДЗ-ветка)** | — |
> Platform, Identity, SchoolOrg, Timetable, Contingent, AiCore, Files

> `Tutoring` | … | `lsn_*` (**кроме `lsn_assignments` → Journal**), `ai_sessions`, … |

> DP-03 | журнал/ДЗ | `Journal` |

**Вывод:** в отличие от `edu_*`/`idt_class_subjects` фазы P3 (карта не называла владельца,
D34 — гейт P0.9), у W3 владелец назван поимённо для ВСЕХ таблиц волны, включая
`lsn_assignments`. Гейта владения у этой фазы нет.

## B. §3.3 — таблицы домена `jrn_` дословно

Заголовок раздела: «3.3 Журнал/дневник `jrn_` (M3; Ed-Fi: Grade/AttendanceEvent;
OneRoster: LineItem/Result/Category/ScoreScale)».

**jrn_grade_scales** — шкалы оценивания (`school_id NULL` = платформенные пресеты)
`school_id? → org_schools · name str(100) · scale_type str(20) (numeric_5/numeric_10/numeric_100/percent/letter/pass_fail/custom) · config jsonb (значения, проходной, маппинг в balls) · is_active bool=true · ts`

**jrn_grade_categories** — категории работ (контрольная/домашняя/ответ у доски) с весами
`school_id → org_schools · name str(100) · weight decimal(5,2)=1 · color str(7)? · is_active bool=true · ts`

**jrn_class_sessions** — проведённый/плановый урок класса = строка журнала
`school_id → org_schools · class_id → org_classes · class_subject_id → idt_class_subjects · timetable_entry_id? → sch_timetable_entries · date date · period_id? → sch_periods · topic str? · conducted_by? → users · status str(20)=planned (planned/held/cancelled) · notes text? · ts`
`unique(class_subject_id, date, period_id) · index(class_id, date)`

**jrn_marks** — оценки. ИНВАРИАНТ: строку создаёт ТОЛЬКО человек (учитель/админ).
AI никогда не пишет сюда — его предложение живёт в `jrn_submissions.ai_*` / `ai_tasks`
до подтверждения (Concept §5).
`school_id → org_schools · student_id → users · class_subject_id → idt_class_subjects · class_session_id? → jrn_class_sessions · assignment_id? → lsn_assignments · submission_id? → jrn_submissions · term_id? → org_terms · mark_kind str(20) (current/homework/test/quiz/term/year/exam) · value str(10) · numeric_value decimal(6,2)? (для агрегатов) · scale_id → jrn_grade_scales · category_id? → jrn_grade_categories · weight decimal(5,2)=1 · comment str? · graded_by → users · source str(10)=manual (manual/ai_confirmed) · ai_task_id? → ai_tasks · corrects_mark_id? → jrn_marks self-FK (DP-03 D-1 — append-only коррекция, инв. 19) · ts`
`index(student_id, class_subject_id, term_id) · index(class_session_id)`

**jrn_attendance** — посещаемость (Ed-Fi StudentAttendanceEvent)
`school_id → org_schools · class_session_id → jrn_class_sessions · student_id → users · status str(15) (present/absent/late/excused/remote) · minutes_late smallint? · excuse_type str(20)? (sick/family/school_event/other) · comment str? · marked_by → users · ts`
`unique(class_session_id, student_id) · index(student_id, school_id)`

**jrn_behavior_notes** — замечания/похвалы/наблюдения
`school_id → org_schools · student_id → users · class_session_id? → jrn_class_sessions · author_id → users · kind str(15) (praise/remark/incident/observation) · severity str(10)? (info/minor/major) · text text · is_visible_to_parent bool=true · ai_task_id? → ai_tasks (создано диктовкой) · ts`
`index(student_id, created_at)`

**jrn_submissions** — сдача ДЗ + пайплайн автопроверки
`assignment_id → lsn_assignments · student_id → users · attempt smallint=1 · status str(20)=assigned (assigned/submitted/ai_checked/teacher_reviewed/returned/late) · submitted_at ts? · content_text text? · answers jsonb? · ai_task_id? → ai_tasks · ai_feedback jsonb? (разбор ошибок по заданиям) · ai_suggested_value str(10)? · ai_confidence float? · teacher_feedback text? · reviewed_by? → users · reviewed_at ts? · mark_id? → jrn_marks · ts`
`unique(assignment_id, student_id, attempt)`
Файлы сдачи (фото тетради) — `att_files` morphs. Поток: submitted → агент «Проверка ДЗ»
(ai_tasks, confirm) → учитель видит ai_feedback → правит/подтверждает → создаётся
jrn_marks (source=ai_confirmed) → returned.

**jrn_mark_disputes** — спор по оценке (DP-03 D-2; сценарий 5)
`school_id → org_schools · mark_id → jrn_marks · raised_by → users (родитель/ученик) · reason text · status str(15)=open (open/under_review/upheld/dismissed) · resolved_by? → users · resolution text? · resolved_at ts? · ts`
`index(mark_id)`

**Отсутствие `school_id` (дословно):** у `jrn_submissions` колонки `school_id` в §3.3 НЕТ
(перечень полей выше — полный). У `jrn_grade_scales` `school_id` **nullable** (платформенные
пресеты).

## C. `lsn_assignments` — носитель задания (as-is + additive канона)

As-is определение (§1, миграция `2026_06_17_000480_create_lsn_assignments_table.php`) —
дословный состав колонок:

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `source` | string(30) | `teacher/parent/textbook_photo/ai_generated/course_step` (DP-03 §0) |
| `created_by` | uuid?, index | → `users`, nullOnDelete |
| `class_id` | uuid?, index | → `org_classes`, nullOnDelete |
| `student_id` | uuid?, index | → `users`, nullOnDelete |
| `discipline_id` | uuid, index | → `edu_disciplines`, cascadeOnDelete |
| `material_id` | uuid?, index | → `edu_materials`, nullOnDelete |
| `textbook_page_id` | uuid?, index | → `lib_pages`, nullOnDelete |
| `course_step_id` | uuid?, index | → `crs_steps`, nullOnDelete |
| `title` | string? | — |
| `description` | text | — |
| `topics` | jsonb? | — |
| `due_at` | timestamp? | — |
| `created_at` | timestamp? | — |

Additive канона (§2, строка таблицы — дословно):
`lsn_assignments | class_session_id → jrn_class_sessions · due_visible_to_parent bool default true |
ДЗ, выданное на уроке класса; видимость в дневнике (v1)`

Additive канона на `jrn_marks` (§2): `corrects_mark_id uuid? → jrn_marks (self-FK) (DP-03 D-1)`.

**Факт greenfield:** `lsn_assignments` — as-is-таблица, её миграция входит в 57 снесённых
(D1/D19); `edu_materials`, `lib_pages`, `crs_steps` снесены тем же сносом и волны-владельца
не имеют (F-66 → P0.15). `edu_disciplines` создаёт фаза P3 (D34).

## D. Инварианты 19–24 (§5, «DP-03 — журнал») — дословно

19. `jrn_marks` — append-only per слот: исправление создаёт НОВУЮ строку с
    `corrects_mark_id`, указывающим на исправляемую; исходная строка не подвергается
    UPDATE/DELETE. «Действующая» оценка — последняя строка цепочки коррекции, не являющаяся
    сама предметом более поздней коррекции.
20. `jrn_marks(source=ai_confirmed)` создаётся АТОМАРНО с переходом
    `jrn_submissions(teacher_reviewed → returned)` в одной транзакции сервиса; сервис обязан
    проверить `ai_tasks.status=confirmed` для указанного `ai_task_id` ДО INSERT (усиление
    инв. 1/5 применительно к ДЗ-пайплайну).
21. `jrn_marks(mark_kind ∈ {term, year, exam})` — всегда результат явного действия человека
    (подтверждение предзаполненного расчёта), сервис не создаёт эти строки автономно;
    режим — `jrn.term_mark_finalization_mode`.
22. Расчёт term/year ветвится по `jrn_grade_scales.scale_type`: `numeric_*`/`percent` —
    взвешенное среднее; `pass_fail` — правило `jrn.pass_fail_term_rule`; `letter`/`custom`
    без `config`-маппинга в числовые эквиваленты — расчёт блокируется с явным «требуется
    ручной ввод».
23. Term/year-расчёт для ученика скопирован по ВСЕМ `class_subject_id`, где он был активно
    зачислен в периоде (история `idt_student_enrollments`, инв. 9), не только по текущему —
    покрывает перевод в середине периода.
24. Финализированная term/year-строка НЕ пересчитывается автоматически появлением новых
    текущих/дз-оценок задним числом за уже закрытый период — повторная финализация есть
    явная коррекция человека (цепочка инв. 19).

Смежные инварианты фундамента (§5, 1–8), которые фаза обязана соблюдать:
1 — `jrn_marks` создаёт только человек; `source=ai_confirmed` требует `ai_task_id` со статусом
confirmed. 5 — `ai_tasks.confirm_required=true` → доменное действие не исполняется до
`confirmed`. 7 — все школьные таблицы фильтруются по `school_id` на уровне query-скоупа.
8/11 — `set_values` пишутся только сервисом настроек, читаются через кэшируемый резолвер
user→class→school→default.

Инварианты соседей, которые фаза НЕ реализует, но на которые опирается: 9 (переход класса =
close+open; `jrn_*` не переезжают), 15/16 (идемпотентность материализации и календарные
исключения — доказаны фазой P3).

**Enforcement-реестр:** §5 несёт «Enforcement-реестр инвариантов 74–102 (P6.3, D10)»;
инварианты 1–73 (в т.ч. 19–24) механизма в реестре НЕ имеют — его достраивает P0.11
(тот же факт зафиксирован фазой P3, D38).

## E. DP-03 — процессы, формула, дельты (дословные опоры)

**FSM `jrn_submissions.status` (§2.1)** — 6 состояний, рёбра:
`[*] → assigned` (выдача `lsn_assignments` → submission на каждого адресата) ·
`assigned → submitted` (ученик сдаёт до `due_at`) · `assigned → late` (плановая задача,
автопереход по `due_at`) · `late → submitted` (принятая поздняя сдача, `submitted_at > due_at`) ·
`late → returned` (учитель закрывает без сдачи, оценка создаётся teacher-действием) ·
`submitted → ai_checked` (`ai.homework_check_mode=auto_on_submit` либо ручной запрос) ·
`submitted → teacher_reviewed` (`ai.homework_check_mode=off` — AI пропущен целиком) ·
`ai_checked → teacher_reviewed` (учитель просматривает `ai_feedback`, правит/подтверждает) ·
`teacher_reviewed → returned` (АТОМАРНО создаётся `jrn_marks`) · `returned → [*]`.

Пересдача — **не переход внутри FSM**: новая строка `jrn_submissions(attempt+1, status=assigned)`,
независимый прогон той же FSM; какая попытка учитывается — `jrn.retake_counting_rule`.

**Правило атомарности (инв. 20, §2.1 дословно):** переход `teacher_reviewed → returned` и
создание `jrn_marks` — одна транзакция сервиса; `submission.mark_id` заполняется в том же шаге.
Учитель не может «закрыть» сдачу без оценки (кроме `late → returned` без сдачи — оценка
«н.о.»/0 по политике школы, тоже атомарно).

**Контракт стыка `jrn_submissions ↔ ai_tasks` (§2.2, 4 шага)** — форма фиксируется DP-03,
механика lifecycle `ai_tasks` принадлежит DP-06: (1) `submitted` → `ai_tasks(agent_code=homework_check,
subject_type=jrn_submissions, subject_id=submission.id, confirm_required=true)`; (2) агент
завершил → сервис копирует в `ai_feedback/ai_suggested_value/ai_confidence`, submission →
`ai_checked`, сам `ai_tasks` остаётся в `awaiting_confirmation`; (3) учитель подтверждает →
одновременно `ai_tasks.status=confirmed` + `jrn_marks(source=ai_confirmed, ai_task_id, value=финальное)`
+ `teacher_reviewed → returned`, `mark_id` заполнен; (4) учитель отклоняет целиком →
`ai_tasks.status=rejected`, submission → `teacher_reviewed` БЕЗ `ai_task_id`, оценка `source=manual`.

**Формула итоговых (§2.3, дословно):**
`numeric_value = Σ(mark.numeric_value × mark.weight × category.weight) / Σ(mark.weight × category.weight)`;
`value = round(numeric_value, rounding_mode)`, приведённое к алфавиту шкалы.
Числовой пример: терм1 Σ=26/6 → 4.33 → «4»; терм2 29/6 → 4.83 → «5»; год `average_of_terms`
(4.33+4.83)/2 = 4.58 → «5»; альтернатива `exam_weighted` при `exam_weight_in_year=0.2` и
экзамене 4 → 4.58×0.8 + 4×0.2 = 4.464 → «4».
`value` — литеральная строка `str(10)`, интерпретируемая по `scale_type`; `numeric_value` —
всегда точный decimal и **единственный вход для дальнейшей агрегации** (годовая читает
`numeric_value` термов, не `value`).

**Правило «н/а» (сценарий 8, дословно):** term-строка ВСЕГДА создаётся человеком явно,
значение `value='н/а'` — легитимный литерал `str(10)`, не NULL-отсутствие строки (иначе
неотличимо от «забыли посчитать»).

**Ретро-выставление (сценарий 11):** журнал ДОЛЖЕН разрешать ретро-выставление оценки за
прошлый урок (в отличие от сетки расписания, где ретро-правка запрещена инв. 18); риск
рассинхрона с финализированным термом закрыт инв. 24.

**Сценарий 13 (уважительная причина):** «подтверждающий документ (справка) не привязан
структурно… закрывается НАСТРОЙКОЙ обязательности (`jrn.excused_absence_requires_proof`), не
новой FK-колонкой (morph `att_files` уже универсален)».

**Дельты DP-03 (§3):** D-1 `jrn_marks +corrects_mark_id?` (additive nullable); D-2 новая
таблица `jrn_mark_disputes`; D-3 seed-метаданные — `ai.homework_check_mode.scope_levels`
расширяется до `["school","class","class_subject"]` (владелец — `set_`/фаза P2).

**Открытые вопросы DP-03 §5 (дословно):** (1) кто разрешает спор по оценке — классный
руководитель, автор оценки или школьный администратор (продуктовое решение; допустимый
default — «автор оценки ИЛИ classroom teacher»); (2) retention диспутов и исправлений оценок
несовершеннолетних — юр-пакет; (3) взвешивание термов неравной длительности при расчёте года —
вырост-кандидат.

**Находка DP-03 §0 (не дельта):** `lsn_assignments` имеет ДВА независимых потребителя —
`lsn_tasks` (практика с подсказками в ИИ-сессии, в журнал школы не пишет) и `jrn_submissions`
(формальная сдача на оценку). FK между конкретной попыткой и сдачей фундамент НЕ проводит.

## F. Ключи `set_` категории `journal` (§3.12, дословно) + AI-ключ

| key | тип | дефолт | уровни |
|:--|:--|:--|:--|
| `jrn.behavior_note_parent_visible_default` | bool | true | school |
| `jrn.parent_sees_marks_delay_hours` | int (0–72) | 0 | school |
| `jrn.grade_rounding_mode` | enum(round_half_up/round_half_even/truncate) | round_half_up | school |
| `jrn.term_calculation_weighting` | enum(mark_and_category_weight/category_weight_only/simple_average) | mark_and_category_weight | school |
| `jrn.pass_fail_term_rule` | enum(all_pass_required/majority_pass) | all_pass_required | school |
| `jrn.year_calculation_method` | enum(average_of_terms/exam_weighted) | average_of_terms | school |
| `jrn.exam_weight_in_year` | decimal (0–1) | 0.2 | school |
| `jrn.term_mark_finalization_mode` | enum(teacher_confirm/auto_publish) | teacher_confirm | school |
| `jrn.retake_counting_rule` | enum(latest_attempt/best_attempt/average_attempts) | latest_attempt | **school, class_subject** |
| `jrn.excused_absence_requires_proof` | bool | false | school |
| `jrn.parent_sees_behavior_delay_hours` | int (0–72) | 0 | school |
| `jrn.dispute_hides_mark_pending_review` | bool | false | school |
| `ai.homework_check_mode` | enum(auto_on_submit/on_teacher_request/off) | auto_on_submit | **school, class, class_subject** |

Носитель уровней (§3.12 дословно): `set_values` — `definition_key str(80) → set_definitions.key ·
uuidMorphs(scope) (org_schools/org_classes/users) · value jsonb · updated_by → users`,
`unique(definition_key, scope_type, scope_id)`.

## G. Соседние домены, на которые ссылается W3

- **`att_files`** (§3.8, волна W4 → фаза P5): `school_id? · uploaded_by · uuidMorphs(attachable)? ·
  disk · storage_key · original_name · mime · size_bytes · kind · scan_status · visibility ·
  expires_at`, `index(attachable_type, attachable_id)`. Привязка полиморфная — колонок на стороне
  журнала не требует.
- **`ai_tasks`/`ai_agents`** (§3.10, волна W7 → фаза P8): `ai_tasks.uuidMorphs(subject)?` включает
  `jrn_submissions`; частичный unique `(agent_code, subject_type, subject_id) WHERE status IN
  ('queued','running','awaiting_confirmation')` (инв. 40). Реестр агентов
  (`07_AI_AGENTS_REGISTRY.md`): `homework_check` — autonomy **confirm**, триггер «ученик (сдача) /
  `auto_on_submit`», поток `jrn_submissions → jrn_marks`, `confirm_required=true`.
  `10_AI_DATA_CONTRACT.md` §101: контекст `homework_check` = `jrn_submissions{content_text,answers}` +
  `att_files` + `lsn_assignments` + `jrn_grade_scales/categories`.
- **`org_terms`, `org_calendar_days`, `org_classes`, `idt_class_subjects`, `idt_student_enrollments`** —
  созданы фазами P2/P3.
- **`jrn_parent_digest`/`jrn_school_analytics_daily`** (§3.13, волна W9 → фаза P10, владелец
  `Analytics`) — читают `jrn_marks`/`jrn_submissions`/`jrn_mark_disputes` БЕЗ FK.

Каталог enum'ов §4 содержит: `AttendanceStatus`, `MarkKind`, `SubmissionStatus`,
`MarkDisputeStatus`. **Не содержит:** `scale_type` шкал, `excuse_type`, `kind`/`severity`
поведения, `source` оценки, статус `jrn_class_sessions` (последнее уже зафиксировано фазой P3
как H.8).

## H. Расхождения канона, найденные сверкой (вердикт-кандидат — в `research/07`)

| № | Суть расхождения | Опора (дословно) | Вердикт-кандидат |
|:--:|:--|:--|:--|
| H.1 | **`lsn_assignments` числится «additive», но таблицы не существует** — снесена greenfield'ом; при этом три её FK-колонки указывают на домены без волны-владельца (`edu_materials`, `lib_pages`, `crs_steps`) | §6 «additive lsn_assignments»; §1 as-is-состав; D1/D19 (снос 57 миграций); F-66 (домены без волны) | P4 создаёт минимальную целевую редакцию (владелец назван картой — `Journal`), три FK-колонки откладываются волнам-владельцам (паттерн D25) |
| H.2 | **`jrn_submissions` и `lsn_assignments` не несут `school_id`** — обе выпадают из arch-теста инв. 7 «каждая модель с `school_id` применяет глобальный скоуп» | §3.3 (перечень полей `jrn_submissions` — без `school_id`); §1 (`lsn_assignments` — без `school_id`); §5 инв. 7 | денорм `school_id` + тест согласованности с родителем (паттерн D37 фазы P3), гейт на вердикт P0.10 |
| H.3 | **Контракт-блок P4 обещает «расширить `jrn_class_sessions` additive-миграцией»**, но P3 создаёт таблицу по §3.3 **дословно** (со `status`/`conducted_by`/`topic`/`notes` и индексами в редакции P0.4) — расширять структурно нечего | `phases/P3.md` item P3.3 Scope Included (1); `phases/P4.md` контракт-блок в редакции D36 | reconcile контракт-блока: P4 таблицу структурно не трогает, а достраивает ФАКТ проведения через расширение write-фасада `Journal\Contracts` |
| H.4 | **Инв. 23 не знает о межклассовом потоке**: агрегация «по всем `class_subject_id`, где ученик был активно зачислен» опирается только на `idt_student_enrollments`, а после D35 ученик может учиться в school-scoped учебной группе, членство в которой лежит в составе группы, а не в класс-членствах | §5 инв. 23; D35 (`class_id` nullable + `study_group_id?`); `research/06` §2 | предикат «активен в периоде» = класс-членства ∪ состав учебной группы; расхождение формулировки канона — долг P0.15, канон фазой не правится (D5) |
| H.5 | **Цепочка коррекции ветвится**: `corrects_mark_id` self-FK без уникального ключа — две одновременные коррекции дают два листа, «действующая оценка» инв. 19 становится множеством | F-32 (`CONFIRMED`), §3.3 индексы `jrn_marks` | partial `unique(corrects_mark_id) WHERE corrects_mark_id IS NOT NULL` + unique терминальных `mark_kind` — первичной миграцией (директива P0.6) |
| H.6 | **`jrn.excused_absence_requires_proof` требует `att_files`**, которых нет до волны W4 (фаза P5) | §3.12 ключ; §6 (`att_` — W4); DP-03 сц. 13 | носитель эпизода и колонка-ссылка на документ кладутся сейчас; enforcement обязательности документа включается в P5 (долг адресован явно), собственное файловое хранилище фаза НЕ заводит |
| H.7 | **Дефолтная ветка ДЗ-потока не имеет исполнителя до P8**: `ai.homework_check_mode=auto_on_submit` — платформенный дефолт, но `ai_tasks`/агент `homework_check` приходят волной W7 | §3.12 дефолт; §6 (W7); `07_AI_AGENTS_REGISTRY.md`; D32 (интерактив/AI — поздние фазы) | AI-звено за портом `AiCore\Contracts` без реализации; ветки `off`/`on_teacher_request` работают полностью, `auto_on_submit` деградирует предсказуемо (сдача остаётся `submitted` + аудит), инв. 20 доказывается контракт-тестом частично, полное доказательство — P8 |
| H.8 | **Уровень `class_subject` у ключей `jrn.retake_counting_rule` и `ai.homework_check_mode` не имеет носителя**: `set_values.uuidMorphs(scope)` перечисляет цели `org_schools/org_classes/users` | §3.12 (`set_values`); §3.12 таблица ключей; DP-03 D-3 | гейт: резолвер уровня `class_subject` — вердикт P0.10 + реализация P1.4/сид P1.6; если носителя нет — эскалация, фаза уровень не изобретает |
| H.9 | **`jrn_attendance` не имеет собственной даты и индексов под школьный срез**; `unique(class_subject_id, date, period_id)` при nullable `period_id` не блокирует дублей (NULL≠NULL) | F-11 (`CONFIRMED`) | денорм `date` + `(school_id, date)` + `UNIQUE NULLS NOT DISTINCT`/sentinel — директива P0.4/P0.6, ставится первичными миграциями (для `jrn_class_sessions` — уже фазой P3) |
| H.10 | **Индексы горячих запросов журнала отсутствуют**: `jrn_marks` без `(school_id, class_subject_id, term_id, student_id)` и `(school_id, created_at)`; `jrn_submissions` без `(student_id, status)`/`(assignment_id, status)` | F-2 (`Blocker`, судьи понизили до Major), F-14 | ставятся ПЕРВИЧНОЙ миграцией фазы (директива P0.4) — на greenfield это строка DDL, после старта — миграция с даунтаймом |
| H.11 | **Каталог enum'ов §4 неполон для W3**: нет `scale_type`, `excuse_type`, `kind`/`severity` поведения, `source` оценки | §4 (перечень); §3.3 (значения в прозе) | значения PHP-enum'ов берутся из прозы §3.3 **дословно**; пробел каталога — долг P0.15 (тот же вердикт, что H.8 фазы P3) |
| H.12 | **Кто разрешает спор по оценке — не решено**; retention истории коррекций/диспутов несовершеннолетних — открытый юр-вопрос | DP-03 §5 п. 1 и п. 2 | резолвер по допустимому default'у DP-03 («автор оценки ИЛИ классный руководитель») + новый вопрос владельцу в `open-questions.md`; retention — вход P0.13, фаза только не мешает (append-only) |
| H.13 | **Правило «н/а» и правило видимости родителю живут только в прозе DP-03** — в §5 инвариантов их нет, а витрина родителя (дайджест/дневник) приходит фазой P10 | DP-03 сц. 8/сц. 15, §2.3; §3.13 (витрины — W9) | правило «н/а» реализуется как правило сервиса финализации; предикат видимости родителю (задержки, скрытие спорной) живёт в `Journal\Contracts` как read-политика, а витрина P10 её ВЫЗЫВАЕТ, а не переизобретает |

## I. Что фазой НЕ делается (границы, зафиксированные каноном)

1. **AI-механика** (`ai_tasks` lifecycle, ретраи, кредиты, агент `homework_check`) — DP-06/W7,
   фаза P8 (граница названа в DP-03 §2.2 дословно: «здесь только форма, не механика»).
2. **Файлы сдач и справок** (`att_files`) — W4, фаза P5.
3. **Витрины и дайджест** (`jrn_parent_digest`, `jrn_school_analytics_daily`, дневник родителя) —
   W9, фаза P10 (владелец — `Analytics`, не `Journal`).
4. **Аттестация/ГИА/аттестат** (носители F-37) — P0.7 проектирует, реализует фаза P6.
5. **Материализация сетки, `status planned/cancelled`, инв. 15/16** — фаза P3 (D36).
6. **Уведомления о новых оценках/пропусках** (`ntf_`) — W4, фаза P5; фаза P4 только публикует
   доменные события.
