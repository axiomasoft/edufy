---
type: findings
plan: 2026.08.06-EDUFY-BUILD
created: 2026-08-06
layer: 1
phase: P3
mode: READ-ONLY (разведка канона, правок не вносилось)
sources:
  - docs/03_Dev/Database_Schema (Edufy).md §1 (`idt_class_subjects`, `edu_disciplines`), §3.1, §3.2, §3.3 (`jrn_class_sessions`), §3.12 (ключи `sch.*`), §4 (каталог enum'ов), §5 (инв. 13–18), §6 (волны W1–W9)
  - plans/EDUFY-2/root/10_design/domains/DP-02_org-schedule.md (12 сценариев, §2 процессы, §3 дельты D-1..D-5, §4 инварианты/настройки, §5 открытые вопросы)
  - plans/EDUFY-2/root/10_design/19_MODULE_MAP.md §1 (реестр 21 модуля), §2 (DAG), §4 (маппинг DP→модули), §5 (приписка сущностей delta-schema-v2)
  - findings/canon-revision-audit.md — тела F-34, F-35, F-39, F-42, F-43, F-44, F-45, F-46, F-66
  - phases/P0.md — item P0.8 · phases/P1.md — items P1.4, P1.6 · phases/P2.md + research/05 §1.2
---

# P3 — разведка канона волны W2 (расписание `sch_`, материализация сетки)

> Слой 1. Дословные факты канона по волне W2 и **найденные расхождения**, без авторских
> решений. Решения — `research/06-p3-schedule-and-materialization.md` (слой 2) и `plan.md` §5.
> Разведка READ-ONLY: ни один файл канона в ходе неё не правился.

---

## A. Что канон объявляет волной W2

`docs/03_Dev/Database_Schema (Edufy).md` §6, строка волны — дословно:

> `W2 | sch_ (bell/periods/timetable/changes) + additive idt_class_subjects + `org_class_groups`/`org_class_group_members` (DP-02 D-3/D-4, §3.1) + additive `idt_class_subjects.group_id` (DP-02 D-5) | W1 (org_classes создан ранее as-is/W1-контекст; `org_class_group_members` требует `org_class_groups` — создаётся в этой же волне первым)`

Зависимость объявлена **только** от W1. Слово «as-is» в графе зависимостей — след снятой
конструкции (D1 greenfield): `org_classes` теперь производит фаза P2, а `idt_class_subjects`
(«additive») as-is-таблицей больше не является — её нет вовсе.

## B. Таблицы `sch_` дословно (§3.2)

| Таблица | Состав (дословно §3.2) | Ключи/индексы |
|:--|:--|:--|
| `sch_bell_schedules` | `school_id → org_schools · name str(100) · is_default bool=false · is_active bool=true · ts` | — |
| `sch_periods` | `bell_schedule_id → sch_bell_schedules · number smallint · name str(50)? · starts_at time · ends_at time` | `unique(bell_schedule_id, number)` |
| `sch_timetable_entries` | `school_id → org_schools · class_id → org_classes · class_subject_id → idt_class_subjects · weekday smallint (1–7) · period_id → sch_periods · room_id? → org_rooms · teacher_id? → users (override учителя class_subjects) · week_parity str(10)=any (any/odd/even) · valid_from date · valid_to date? · is_active bool=true · ts` | `index(class_id, weekday)`, `index(school_id, weekday)` |
| `sch_lesson_changes` | `school_id → org_schools · date date · timetable_entry_id? → sch_timetable_entries · change_type str(20) (cancelled/substituted/room_changed/moved/added) · moved_to_date date? (только при moved, DP-02 D-2) · substitute_teacher_id? → users · room_id? → org_rooms · period_id? → sch_periods · class_subject_id? → idt_class_subjects (для added) · comment str? · created_by → users · ts` | `index(school_id, date)` |

Сопредельные таблицы, объявленные волной W2 в §3.1:

| Таблица | Состав | Ключ |
|:--|:--|:--|
| `org_class_groups` | `class_id → org_classes · name str(50) · kind str(20)? (language/level/elective/other) · is_active bool=true · ts` | `unique(class_id, name)` |
| `org_class_group_members` | `group_id → org_class_groups · student_id → users · ts` | `unique(group_id, student_id)` |

§3.1 отдельно оговаривает: «Дизъюнктность подгрупп (ученик — ровно в одной группе каждого
`kind`) — правило приложения, не БД-инвариант (DP-02 §5.2). `sch_timetable_entries`/
`jrn_class_sessions` делты не требуют — привязка к подгруппе выводится транзитивно через
`idt_class_subjects.group_id`».

## C. Целевая таблица материализации (§3.3, домен `jrn_`)

**`jrn_class_sessions`** — «проведённый/плановый урок класса = строка журнала»
`school_id → org_schools · class_id → org_classes · class_subject_id → idt_class_subjects ·
timetable_entry_id? → sch_timetable_entries · date date · period_id? → sch_periods · topic str? ·
conducted_by? → users · status str(20)=planned (planned/held/cancelled) · notes text? · ts`
`unique(class_subject_id, date, period_id) · index(class_id, date)`

DP-02 §1 (шапка) дословно: «целевая таблица материализации `jrn_class_sessions` (§3.3,
**владелец P3.3 — здесь только поток генерации, не схема**)». §6 БД-спеки относит `jrn_` целиком к
волне **W3**. `19_MODULE_MAP.md` §1 строка 49: владелец `jrn_*` — модуль `Journal`; строка 48:
владелец `sch_*` — модуль `Timetable`, назначение модуля дословно включает «**материализация
сетка→сессии**».

## D. Поток материализации (DP-02 §2.2) — дословный порядок источников

Триггер — ночная задача на окно `[сегодня, сегодня + sch.materialization_horizon_days]` по всем
активным школам; точечный триггер — правка сетки/замены/календаря пересчитывает только затронутый
диапазон дат.

Порядок применения на дату D для класса C (приоритет старшинства):

1. `org_calendar_days(school_id, date=D)`: `day_type ∈ {holiday, vacation}` → материализация за D
   **пропускается целиком** (инв. 16); `day_type=study_moved` → вместо `weekday(D)` берётся
   `moved_from_weekday` (D-1); `day_type=exam` — на выбор entries не влияет, только маркер UI.
2. `sch_timetable_entries` c `weekday = эффективный_weekday(D)`, `is_active=true`,
   `valid_from <= D <= valid_to (или NULL)`, `week_parity` совпадает с чётностью недели D по
   правилу `sch.week_parity_rule` → кандидатный набор (одна строка на `class_subject_id`).
3. `sch_lesson_changes(date=D)` модифицирует кандидата ДО записи: `cancelled` → `status=cancelled`;
   `substituted` → кандидат `conducted_by` = `substitute_teacher_id`; `room_changed` → `room_id`
   переопределён; `moved` → строка создаётся **на `moved_to_date`**, исходный слот на `date` не
   материализуется; `added` → строка вне регулярной сетки на `(date, period_id, class_subject_id)`.
4. UPSERT по ключу `(class_subject_id, date, period_id)`; если строка существует со
   `status != planned` — шаг пропускается (инв. 15).

Идемпотентность объявлена дословно: «повторный запуск с тем же входом производит тот же результат
для всех строк в состоянии `planned`; строки `held`/`cancelled` — неизменны относительно
материализации».

FSM `jrn_class_sessions.status` (DP-02 §2.1): `[*] → planned` (материализация) · `planned → planned`
(перегенерация в горизонте) · `planned → cancelled` (`sch_lesson_changes(cancelled)`) ·
`planned → held` (доменное действие журнала — **вне скоупа расписания**) · `cancelled → planned`
(редкий ручной откат) · `held`/`cancelled` — терминальны для материализации.

## E. Инварианты 13–18 дословно (§5, блок «DP-02 — org/schedule»)

13. Учитель (`teacher_id` эффективный: `sch_timetable_entries.teacher_id` ИЛИ
    `idt_class_subjects.teacher_id`, если override не задан) не может иметь двух активных
    `sch_timetable_entries` с пересекающимися `(weekday, period_id, week_parity,
    valid_from..valid_to)` — **сервис создания/правки записи обязан проверять до INSERT/UPDATE**.
14. Класс (`class_id`) не может иметь двух активных пересекающихся `sch_timetable_entries` в одном
    слоте (та же формула), **за исключением** случая, когда обе записи ссылаются на
    `idt_class_subjects` с разными непустыми `group_id` — сервис обязан различать это исключение явно.
15. Материализация `jrn_class_sessions` идемпотентна и НЕ перезаписывает строки, чей `status`
    покинул `planned`.
16. `org_calendar_days(day_type ∈ {holiday, vacation})` — материализация НЕ создаёт строк за эту
    дату вовсе; точечная отмена (`sch_lesson_changes(cancelled)`) на рабочий день, напротив,
    **обязана** материализовать строку со `status=cancelled`.
17. `org_calendar_days(day_type=study_moved)` без `moved_from_weekday` — невалидное состояние.
18. Сервис `sch_timetable_entries` отклоняет запись/правку с эффективным `valid_from` раньше
    текущей даты школы (`org_schools.timezone`).

**Enforcement-реестр §5 покрывает номера 74–102** (P6.3/D10). Для номеров 13–18 механизм в реестре
**отсутствует** — его достраивает item **P0.11** (диапазон 1–73).

## F. Настройки `sch.*` (§3.12, 5 ключей, категория `schedule`)

| key | тип | дефолт | уровень | закрывает |
|:--|:--|:--|:--|:--|
| `sch.absence_short_term_threshold_days` | int (1–30) | 5 | school | граница «разовая замена» vs «временная передача» (DP-02 сц. 3) |
| `sch.room_overlap_check_mode` | enum(enforce/warn/off) | warn | school | двойное бронирование кабинета (сц. 6) |
| `sch.week_parity_rule` | enum(iso_calendar_week/term_relative) | iso_calendar_week | school | источник счёта номера недели (сц. 7) |
| `sch.materialization_horizon_days` | int (1–90) | 14 | school | окно материализации (§2.2) |
| `sch.substitute_notice_highlight_hours` | int (0–168) | 48 | school | подсветка новой замены в UI |

Все пять объявлены каноном → сидируются item'ом **P1.6** («все ключи `set_`, объявленные каноном
на момент исполнения»). Фаза P3 их **читает** через `SettingsPort` (P1.4), не заводит.

## G. Что говорят находки аудита, адресованные волне

| Находка | Severity/статус | Суть (дословно «что менять») | Кто чинит |
|:--|:--|:--|:--|
| F-42 | Major / CONFIRMED | «Сформулировать инварианты 13-14 и room-overlap по пересечению интервалов `sch_periods.starts_at..ends_at`, а не по равенству `period_id`» | P0.8 (формулировка) → **P3** (реализация) |
| F-39 | Major / CONFIRMED | «Сделать учебную группу school-scoped сущностью и разрешить `idt_class_subjects` висеть на группе, а не только на классе» | P0.8 → **P3** |
| F-35 | Major / CONFIRMED | «Добавить скоуп периода (`grade_from`/`grade_to` либо связь term↔параллель) и включить `term_type` в уникальный ключ» | P0.8 → **P2** (создаёт `org_terms`), потребитель — P3 (`week_parity_rule=term_relative`) |
| F-34 | Major / CONFIRMED | «Ввести скоуп исключения (nullable grade/class_id) и значения `day_type` quarantine/distance с правилом "уроки создаются, режим=дистант"» | P0.8 → P2 (таблица) + **P3** (поведение материализации) |
| F-44 | Minor / CONFIRMED | «Пометить клон-запись признаком временного замещения (замещаемый учитель, период, причина)» | P0.8 → **P3** |
| F-43 | Minor / CONFIRMED | «Привязать шкалу к преподаванию (`idt_class_subjects.scale_id`) и валидировать `jrn_marks.scale_id` против неё» | P0.8 → **P3** (колонка на `idt_class_subjects`) + P4 (валидация оценок) |
| F-45 | Minor / CONFIRMED | school-scoped событие с участниками/явкой | P0.8 (носитель) → волна-владелец назначается P0.15; **вне P3** |
| F-46 | Minor / CONFIRMED | явное решение по питанию/медкабинету | P0.8 (вердикт `Won't`/«на вырост»); **вне P3** |
| F-66 | — | порядок волн подчинён снятой конструкции «as-is + дельта» | P0.15 |

Сценарии отказа F-42 и F-39 дословно упираются в вещи, которые строит именно эта фаза: «Учитель
ведёт 3А по "младшей" сетке и 6Б по "основной" одновременно — `period_id` различны, инварианты не
срабатывают, конфликт обнаруживается только в первый учебный день» (F-42); «Сборная группа физики
из 10А и 10Б требует либо два параллельных `class_subject` с раздвоенным журналом, либо фиктивный
класс, дающий ученику второе активное членство и упирающийся в partial-unique инв. 75» (F-39).

---

## H. Расхождения канона, найденные разведкой (нумерация ссылается из слоя 2 и D-лога)

### H.1 `sch_timetable_entries` ссылается на две таблицы, у которых нет ни волны, ни модуля-владельца

`sch_timetable_entries.class_subject_id → idt_class_subjects.discipline_id → edu_disciplines`.

- `idt_class_subjects` (§1, as-is-миграция `2026_06_17_000330`) и `edu_disciplines` (§1,
  `2026_06_17_000140`) **снесены greenfield'ом** (D1/D19 — периметр `database/migrations/**`).
- §6 объявляет `idt_class_subjects` «additive» — то есть предполагает, что таблица существует.
  После greenfield'а это ложная посылка (тот же класс дефекта, что F-66).
- `19_MODULE_MAP.md` §1: реестр 21 модуля **не приписывает** ни `edu_*`, ни `prg_*`, ни
  `idt_class_subjects` ни одному модулю (grep по карте: совпадений 0). §5 карты приписывает
  владельцев только 26 сущностям `delta-schema-v2.md`, as-is-домены в неё не входят.
- `research/05` §1.2 уже адресовал `idt_class_subjects` фазе P3, но вопрос **`edu_disciplines`**
  (её FK-предок) там не поднимался.

**Следствие:** без вердикта фаза P3 физически не может создать ни одну таблицу `sch_`.

### H.2 F-39 (school-scoped учебная группа) ломает `class_id NOT NULL` в сетке и в сессиях

`sch_timetable_entries.class_id → org_classes` и `jrn_class_sessions.class_id → org_classes` —
обязательные колонки. Межклассовый поток (сборная физика 10А+10Б) единого класса не имеет.

`Scope Included` P0.8 по F-39 ограничен формулировкой «учебная группа — school-scoped сущность;
`idt_class_subjects` может висеть на группе, а не только на классе», а `Scope Excluded` P0.8 прямо
выносит «материализацию сетки (фаза P3)». То есть **носитель потока в сетке и в сессии каноном не
назначен** — дыра между P0.8 и P3.

### H.3 Исключение инв. 14 сформулировано под партицию класса и на потоке не работает

Инв. 14 разрешает две записи в одном слоте, только если `idt_class_subjects.group_id` различны и
непусты. Для school-scoped потока правильный предикат — **пересечение состава учеников**: ученик
10А, ушедший на поток физики, обязан считаться занятым и в слоте своего класса тоже. Формулировка
«по `class_id`» этого не выражает ни до, ни после интервальной переформулировки F-42.

### H.4 Материализация принадлежит W2, а её целевая таблица — W3

DP-02 §1: «владелец `jrn_class_sessions` — P3.3 (журнал), здесь только поток»; §6: `jrn_` целиком в
W3; `19_MODULE_MAP` §1: «`Timetable` … материализация сетка→сессии». Контракт-блок фазы P3 плана
объявляет «Производит: материализацию сетка → `jrn_class_sessions`», контракт-блок фазы P4 —
«Производит: схему `jrn_`» и «Потребляет: … материализованные сессии (P3)». **Круговая зависимость
контрактов двух фаз**: P3 пишет в таблицу, которую создаёт P4, а P4 потребляет её содержимое от P3.

Побочное следствие: инварианты 15 и 16 (идемпотентность и календарные исключения) в фазе P3 без
таблицы **недоказуемы** — то есть заявление Phase Context «сетка материализуется» было бы
непроверяемым.

### H.5 Интервальная переформулировка 13/14 несовместима с механизмами «partial unique»/«EXCLUDE»

Время слота живёт в `sch_periods.starts_at/ends_at`, а проверяемая строка — в
`sch_timetable_entries`. Postgres-ограничения (`UNIQUE`, `EXCLUDE USING gist`) работают только по
колонкам **своей** таблицы, поэтому интервальный предикат F-42 без денормализации времени на строку
сетки в БД-ограничение не превращается. Канон (инв. 13) при этом называет механизм словом
«сервис» — а сервисная проверка «до INSERT» не выдерживает гонку двух параллельных записей (ровно
та причина, по которой D28 предпочёл индекс сервису для членств).

Enforcement-реестр §5 механизма для 13/14 не содержит (см. §E) — его назначает P0.11.

### H.6 `sch_periods` не несёт `school_id` — инвариант 7 к ней машинно не применим

Инв. 7 («все школьные таблицы фильтруются по `school_id` на уровне query-скоупа»), enforcement —
глобальный скоуп + arch-тест P1.4 («каждая модель с колонкой `school_id` применяет скоуп»).
`sch_periods` привязана к школе только транзитивно (`bell_schedule_id → sch_bell_schedules.school_id`),
`org_class_group_members` — тоже транзитивно (`group_id`). Модель без колонки просто **выпадает из
arch-проверки**: дыра не краснеет, её не видно.

### H.7 Перенос/добавление урока не покрыты инвариантами непересечения

Инв. 13/14 сформулированы над `sch_timetable_entries`. `sch_lesson_changes(change_type ∈ {moved,
added})` создаёт урок в слоте, который может быть уже занят (у того же класса, учителя или
кабинета), и ни один инвариант этого не ловит. DP-02 §5 такой дыры не называет.

### H.8 Каталог enum'ов §4 не содержит наборов `sch_`

§4 несёт `RoomType`, `TermType`, `ClassGroupKind` и др., но **не содержит** наборов
`change_type` (cancelled/substituted/room_changed/moved/added), `week_parity` (any/odd/even),
`day_type` (study_moved/holiday/vacation/exam/event + quarantine/distance после F-34) и
`jrn_class_sessions.status` (planned/held/cancelled). Значения живут только в прозе §3.1/§3.2/§3.3.
Правка каталога — работа канона (P0), не волновой фазы (§2 плана, D5).

### H.9 `week_parity_rule = term_relative` после F-35 неоднозначен

F-35 вводит скоуп периода по параллели (`grade_from`/`grade_to`). Значит «начало периода» перестаёт
быть единственным для школы: у 5–9 четверти, у 10–11 полугодия. Правило счёта чётности недели
`term_relative` обязано указывать, **период какой параллели** берётся за точку отсчёта. DP-02 §4.2
писался до F-35 и этого не оговаривает.

### H.10 Порог длительной замены — настройка, но признак замещения ей не связан

`sch.absence_short_term_threshold_days` (§F) разделяет «разовая замена → `sch_lesson_changes`» и
«временная передача → клон `sch_timetable_entries`». F-44 требует пометить клон признаком
замещения. Связки «клон создан по порогу ⇒ признак обязателен» канон не формулирует — без неё
признак останется необязательной колонкой, которую забудут заполнить (класс дефекта «носитель есть,
enforcement'а нет», ср. D30).

### H.11 Вторая смена — «без делты», и это подтверждено дважды

DP-02 сц. 10: «распределение по сменам полностью выражается выбором `bell_schedule_id`/`period_id`
при создании `sch_timetable_entries`, отдельного поля "смена" не требуется (YAGNI)». F-42 при этом
строит свой сценарий отказа именно на нескольких сетках. **Вывода «нужна колонка `shift`» ни один
источник не делает** — фиксируется явно, чтобы фаза не изобрела поле «для удобства».

### H.12 Дизъюнктность подгрупп сознательно не enforced

DP-02 §5 п. 2: «школа технически может включить ученика в обе языковые подгруппы одновременно…
Это доменное правило приложения…, не инвариант БД… Зафиксировано как правило реализации, **не
требует эскалации**». Разведка подтверждает: это осознанное решение канона, а не пропуск.

---

## I. Сводка: что фаза получает готовым и чего у неё нет

**Готово к моменту P3** (при штатном порядке P0 → P1 → P2 → P3):

- `Modules/Timetable` и `Modules/Journal` — пустые скелеты (P1.2); `TenantContext` + глобальный
  скоуп + arch-тест, `SettingsPort`, `StateMachinePort`, `AuditPort`, шина событий (P1.4/P1.5);
  `phpunit.xml`, конвенция фабрик, сид `set_`-ключей включая пять `sch.*` (P1.6).
- `org_schools` (+`timezone`), `org_classes`, `org_buildings`, `org_rooms`, `org_academic_years`,
  `org_terms` (в редакции F-35), `org_calendar_days` (в редакции F-34), `users`, `idt_school_staff`,
  членства и школьный контекст AzGuard (P2).
- Отревизованный канон: интервальные формулировки 13/14, school-scoped учебная группа, скоуп
  периода и календаря, `idt_class_subjects.scale_id`, признак замещения (P0.8); enforcement-реестр
  1–102 (P0.11); PK/`ON DELETE`/CHECK-конвенции (P0.3/P0.6); контракт событий (P0.9).

**Нет ни у кого** (адресат обязан быть назначен, иначе фаза встанет):

| Чего нет | Кем должно быть назначено |
|:--|:--|
| волна-владелец домена `edu_`/`prg_`/`lib_` | P0.15 (F-66) |
| модуль-владелец `edu_*`, `prg_*`, `idt_class_subjects` в карте 21 модуля | P0.9 (карта модулей) |
| механизм инвариантов 13–18 в enforcement-реестре | P0.11 (диапазон 1–73) |
| носитель межклассового потока в `sch_timetable_entries`/`jrn_class_sessions` | дыра между P0.8 и P3 → решается в P3 (H.2) |
