# P13 — разведка канона WD-3 (`gov_`) и WD-5 (`mkt_`) — READ-ONLY

> Слой 1 (сырьё). Дата: 2026-08-07. Метод: чтение канона без правок.
> Каждый факт несёт ссылку `<файл>:<строка>`.
> Сокращения путей: `DB` = `docs/03_Dev/Database_Schema (Edufy).md`;
> `DP-10` = `plans/EDUFY-2/root/10_design/domains/DP-10_ministry-contour.md`;
> `DP-13` = `plans/EDUFY-2/root/10_design/domains/DP-13_tutor-marketplace.md`;
> `FSM-03` = `plans/EDUFY-2/root/10_design/processes/FSM-03_tutor-course-lifecycle.md`;
> `MAP` = `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`;
> `DELTA` = `plans/EDUFY-2/root/delta-schema-v2.md`;
> `ROADMAP` = `plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md`;
> `CHILD` = `plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`.

---

## A. WD-3 министерский контур

Заголовок раздела канона (`DB:1720`):

```
### 3.14 Министерский контур `idt_ministry_staff`/`org_school_ministry_history`/`gov_` (M11; волна EDUFY-2 P2.2, DP-10)
```

Преамбула (`DB:1722-1723`):

```
Вход: `delta-schema-v2.md` §1.1 №1–4. Изоляция от репетиторского контура —
инв. 80 (§5, канон волны); read-only буквально — инв. 81.
```

### A.1 DDL дословно

#### `idt_ministry_staff` — членство чиновника министерства (новая) — `DB:1725-1740`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `user_id` | uuid | → users |
| `ministry_id` | uuid | → org_ministries (as-is) |
| `position` | string(100)? | — |
| `appointed_at` | date? | — |
| `revoked_at` | date? | — |
| `is_active` | boolean = true | — |
| `created_at`/`updated_at` | timestamp | — |

Дословно после таблицы (`DB:1738-1740`):

```
`unique(user_id, ministry_id)`. Членство порождает роль чиновника (вердикт
DP-09/ACCESS §1); `idt_school_staff` непригодна (`school_id` NOT NULL). Close,
не delete.
```

Индексов, кроме `unique(user_id, ministry_id)`, канон НЕ объявляет.

#### `org_school_ministry_history` — история подчинения школы министерству (новая) — `DB:1742-1757`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `school_id` | uuid | → org_schools |
| `ministry_id` | uuid | → org_ministries |
| `valid_from` | date | — |
| `valid_to` | date? | NULL = активная строка |
| `reason` | string(100)? | — |
| `created_by` | uuid | → users |
| `created_at`/`updated_at` | timestamp | — |

Дословно (`DB:1755-1757`):

```
`unique(school_id, valid_from)`. Источник истины периодов подчинения
(close+open, паттерн инв. 9); `org_schools.ministry_id` (as-is) — денорм
текущего значения (инв. 83).
```

#### `gov_ministry_school_stats_daily` — дашборд чиновника, read-model (новая) — `DB:1759-1777`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `ministry_id` | uuid | → org_ministries |
| `school_id` | uuid | → org_schools |
| `date` | date | — |
| `attendance_rate` | decimal(5,4)? | — |
| `avg_mark` | decimal(5,2)? | — |
| `students_active_count` | integer = 0 | — |
| `classes_count` | integer = 0 | — |
| `staff_active_count` | integer = 0 | — |
| `created_at`/`updated_at` | timestamp | — |

Дословно (`DB:1774-1777`):

```
`unique(ministry_id, school_id, date)`. Nightly job; источники — ТОЛЬКО
school-scoped агрегаты школ юрисдикции на дату (по `org_school_ministry_
history`); `ministry_id` в строке = снапшот подчинения на дату — не
содержит PII несовершеннолетних (инв. 82).
```

#### `gov_school_contingent_snapshots` — регламентный годовой поток (ОО-1) (новая) — `DB:1779-1801`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `school_id` | uuid | → org_schools |
| `ministry_id` | uuid? | → org_ministries |
| `academic_year_id` | uuid | → org_academic_years |
| `snapshot_date` | date | — |
| `students_total` | integer | — |
| `students_by_grade` | jsonb | — |
| `admissions_count` | integer = 0 | — |
| `withdrawals_count` | integer = 0 | — |
| `graduates_count` | integer = 0 | — |
| `staff_total` | integer? | — |
| `payload` | jsonb? | — |
| `submitted_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

Дословно (`DB:1798-1801`):

```
`unique(school_id, snapshot_date)`. Регламентный поток класса ОО-1
(RAG:✅ P1.3, приказ №483) — зафиксированный факт, не кэш; источник счётчиков
движения — `idt_school_enrollments` (§3.16, `entry_basis`/`exit_basis` по
датам, DP-12 §6.3).
```

Блок «Попытка закрытия маппинга ОО-1 (P6.3)» — `DB:1803-1824`, ключевая
формулировка (`DB:1813-1817`):

```
**`[UNVERIFIED]` сохраняется**:
построчный маппинг граф бланка → колонки `gov_school_contingent_snapshots`
НЕ закрыт — причина: первичный DOC/PDF бланка не был доступен веб-поиску в
рамках этого item'а (не «забыли проверить» — RAG предпринят, источник
недостижим инструментами сессии).
```

Две редакции бланка (`DB:1804-1809`): приказ Росстата №358 от 12.08.2024
(отчёт за 2024/2025, срок до 15.10, данные на 20.09) и приказ Росстата №483
от 16.09.2025 (за 2025/2026). Какой именно целевой — открытая позиция
(`DB:1821-1824`).

Дисклеймер по backfill'у (`DB:2014-2020`):

```
**Дисклеймер:** backfill-строки
и производные от них показатели (`gov_ministry_school_stats_daily`/
`gov_school_contingent_snapshots` за периоды ДО выката волны) НЕ являются
источником для государственной сертификации/отчётности (ОО-1 и аналоги) —
ретро-история восстановлена по эвристике, не по первичным документам школы;
начиная с даты выката волны все новые строки — точные (инв. 92 enforced
сервисом зачисления).
```

### A.2 Инварианты 80–84 — тела дословно + механизм

Тела (§5, блок «DP-10 — министерский контур», `DB:2593-2608`):

```
80. Изоляция репетиторского контура от гос-агрегатов (платформенный;
    периметр — `tut_*`, `crs_*`-прогресс B2C, `ai_*` с `school_id=NULL`,
    B2C-`bil_`-держатели, `idt_knowledge_map`/`idt_student_profiles`, **весь
    домен `mkt_*`** — консолидация §3.2 delta-schema-v2, инв. 97).
81. Роль чиновника — read-only буквально (только `gov.*.view`).
82. Министерские витрины (`gov_*`) не содержат PII несовершеннолетних —
    носитель: `gov_ministry_school_stats_daily` агрегирует ТОЛЬКО числовые
    показатели (§3.14).
83. Подчинение школы министерству — история close+open
    (`org_school_ministry_history`, §3.14).
84. Школа без министерства невидима министерскому контуру — носитель:
    `gov_ministry_school_stats_daily`/`gov_school_contingent_snapshots`
    строятся ТОЛЬКО по школам с активной строкой `org_school_ministry_
    history` на дату.
```

Enforcement-реестр (`DB:2656-2662` — преамбула, `DB:2672-2676` — строки):

Преамбула дословно:

```
Каждому канон-номеру — явная точка проверки, механизм СТРОГО из закрытого
набора D10 (сервис / partial unique index / инвариант-тест схемы / линтер
deprecated-полей и периметра / каталог-тест роли); критерий выбора — D12
(«повторные строки допустимы, активная — одна» → partial unique; платформенно-
поведенческий класс → сервис/тест/линтер). Строк `[NEEDS DECISION]` — 0.
```

| № | Механизм | Носитель (design-указание) | Строка |
|:-:|:--|:--|:--|
| 80 | сервис (80а) + линтер периметра (80б) | 80а: query-scope guard — `gov_*`-агрегаты читают ТОЛЬКО school-scoped источники; 80б: grep-тест периметра (`tut_*`, `crs_*`-прогресс B2C, `ai_*` c `school_id=NULL`, B2C-`bil_`-держатели, `idt_knowledge_map`, `idt_student_profiles`, весь `mkt_*` — §3.2 delta-schema-v2) против кода `gov_*` | `DB:2672` |
| 81 | каталог-тест роли | Permission-набор роли чиновника ⊆ `{gov.*.view}` — write-грантов нет ни одного | `DB:2673` |
| 82 | инвариант-тест схемы | Allowlist колонок `gov_ministry_school_stats_daily`/`gov_school_contingent_snapshots` — только числовые агрегаты/справочные ID, PII-колонок несовершеннолетнего нет | `DB:2674` |
| 83 | сервис + unique index (уже заложен §3.14) | Единая точка смены подчинения (close+open транзакция) поверх `org_school_ministry_history(school_id, valid_from)` | `DB:2675` |
| 84 | сервис | Построение `gov_*`-витрин фильтрует школы ТОЛЬКО по активной на дату строке `org_school_ministry_history` (join, не LEFT JOIN) | `DB:2676` |

Консолидация периметра инв. 80 × MK-1 — `DELTA:141-149`, дословно:

```
DP-10 перечислял состав изолируемого B2C-контура до появления домена `mkt_`
(параллельный авторинг). Консолидированный периметр инв. 80 (канон для P6):
`tut_*`, `crs_*`-прогресс B2C, `ai_*` с `school_id=NULL`, B2C-`bil_`-держатели,
person-level сущности (`idt_knowledge_map`, `idt_student_profiles`) **и весь
домен `mkt_*`** (инв. 97). Совместимо by construction: в `mkt_` нет
`school_id`, enforcement-точка 80(а) («только school-scoped источники») его
уже исключает; перечень дополнен для проверяемости 80(б) (grep по префиксам).
```

Исходные (DP-источник) формулировки 80–84 с enforcement-точками — `DP-10:151-188`
(тексты длиннее канон-номеров; DP-тексты по правилу P6.2 не переписываются,
`DB:2573`).

### A.3 DP-10: процессы, роли, витрины, ОО-1

**Несущее уточнение «read-only» (`DP-10:43-58`)** — дословно ключевое:

```
«read-only
доступ» министерства реализуется как **витрина/дашборд поверх агрегатов**
(SEA-паттерн PowerSchool/Infinite Campus: View + no edit + исправления
«спускаются» школе), а НЕ как роль с прямым read-доступом к операционным
таблицам школы. Вышестоящему контуру нужны **два разных потока**: (1)
регламентный годовой снапшот+движения класса ОО-1 и (2) оперативный агрегатный
дашборд (успеваемость/посещаемость/контингент).
```

Персональный поток в ФГИС «Моя школа» (`DP-10:49-58`) — «исходящая
machine-to-machine интеграция платформы, НЕ видимость роли чиновника внутри
Edufy; интеграционные протоколы — вне design-волны».

**Роль/членство (`DP-10:89-95`):** `idt_ministry_staff` по образцу
`idt_school_staff`; период полномочий `appointed_at`/`revoked_at` + `is_active`
(close, не delete).

**AzGuard-скоупинг (`DP-10:97-110`):**
- панель `gov` — новая, четвёртая (к `app`/`admin`/`api`);
- `AuthorizationContext(panelId='gov', contextType='ministry', contextId=ministry_id)`;
- роль `MinistryOfficialRole` назначается контекстно через
  `ContextualRoleGrantSource` из активных `idt_ministry_staff`.

**Строка матрицы видимости (`DP-10:112-124`)** — вердикты чиновника:
к ученику/учителю/родителю — `write: forbidden; see: none`;
к администрации школы юрисдикции — `write: forbidden (msg_-контур не подключён);
see: directory (ФИО/должность руководства школ юрисдикции)`;
к школе юрисдикции — `see: dashboard (gov_-агрегаты: успеваемость/посещаемость/
контингент, периоды своего подчинения)`; к школе вне юрисдикции/частной —
`see: none (включая факт агрегатов — сц.2)`; к репетиторскому контуру —
`see: none — платформенный инвариант 80, ослабить нельзя`.

**Дельты D-1..D-4 (`DP-10:135-140`)** совпадают дословно с DDL §3.14
(сверено пополям); отличие — D-3 в DP-10 указывает источники как
«ТОЛЬКО school-scoped `jrn_`/`idt_`-агрегаты школ юрисдикции на дату (по D-2)»
(`DP-10:139`), в §3.14 сокращено до «school-scoped агрегаты» (`DB:1774-1775`).

**Что явно НЕ постулируется (`DP-10:142-145`):** иерархия министерств
(`parent_ministry_id`); `gov_`-экспортные джобы/очереди ФГИС; consent-тип для
агрегатов.

**`set_`-ключи (`DP-10:190-198`):** «Новых ключей нет (счётчик: 0)»; отклонены
(а) «передавать ли статистику министерству» — не настройка школы;
(б) порог подавления малых агрегатов (k-anonymity) — «кандидат БУДУЩЕГО
платформенного ключа c `platform_minimum`, но вводить его до юр-вердикта §5.1 —
постулирование без сценария».

**Consent-плоскость (`DP-10:200-208`):** новый `ConsentType` НЕ вводится —
витрины по инв. 82 не содержат ПДн.

**Открытые вопросы DP-10 (`DP-10:210-231`):** 1) k-anonymity малых агрегатов;
2) иерархия министерств (не постулируется); 3) законное основание персональной
ФГИС-интеграции `[UNVERIFIED]`; 4) FSM-кандидаты P3 — смена подчинения школы,
упразднение/правопреемство министерства.

**Модуль (`MAP:51`)** — дословно:

```
| `Government` | министерский контур (§C): реестр министерств, членство чиновника, история подчинения школ, read-only витрины `gov_` (инв. 80–84 — изоляция) | §C (DP-10; вне M-нумерации) | `org_ministries`, `org_school_ministry_history` (№2), `idt_ministry_staff` (№1), `gov_ministry_school_stats_daily` (№3), `gov_school_contingent_snapshots` (№4) | — | Platform, Identity, SchoolOrg, Contingent, Analytics |
```

Обоснование отдельного модуля — `MAP:258-263`. Владельцы таблиц —
`MAP:204-207` (№1–4 → Government). `org_regions` в реестре владения `MAP`
НЕ фигурирует (см. §D).

### A.4 k-анонимность и allowlist источников — что канон говорит буквально

**Число k впервые появляется только в roadmap/плановом слое, не в БД-спеке.**

- `ROADMAP:39` — дословно: «WD-3 — министерский контур | … инв. 80–84; **k≥5
  для `gov_*`-агрегатов (D17)** | Ф2, активация — триггер B2G-пилота …».
- `ROADMAP:55` — «директорская витрина — источник `gov_*`-агрегатов WD-3
  (school-scoped, k≥5 по D17)».
- `CHILD:179` — «…no-PII в витринах (инв. 82) … ; **k-anonymity k≥5 для всех
  `gov_*`-агрегатов (D17)**; мин-во НЕ участник соц-поверхностей».
- `CHILD:53`, `CHILD:184`, `CHILD:323` — те же k≥5.
- Вердикт владельца дословно, `plans/EDUFY-2/findings/P6-coverage-review.md:183`:
  «`Вердикт владельца OQ-5.3 (2026-07-11, D17): На вопрос про k-anonymity
  владелец выбрал «k≥5» — это минимальный порог группы для gov_*-агрегатов
  министерского контура, ниже которого агрегат не публикуется.`»
- `plans/EDUFY-2/open-questions.md:66-77` — OQ-5 Resolved → D17, «OQ-5.3 — k≥5»;
  строка «Куда» (`:76-77`): «enforcement-точки OQ-5.2/5.3 — вход в P6 (уже
  отражено enforcement-реестром 74–102)».
- `plans/EDUFY-2/plan.md:124` — D17 целиком.
- `DELTA:233` — «k-anonymity порог — после юр-вердикта».

**В `DB` §5 (инварианты 74–102) и в enforcement-реестре слова «k», «аноним»,
«порог» НЕТ вообще** — grep по `DB` на `k-аноним|k-anon|k≥|подавлени` даёт 0
попаданий. См. §C-WD-1.

**Единственное место в `docs/03_Dev/**`, где число k названо** —
`docs/03_Dev/Phase2_Design_Drafts.md:73-76` (документ помечен
`tags: draft, gated`, `:16-17` «Gated — не реализовывать до валидности MVP»):

```
**Правила агрегации (анти-деанонимизация):**
- Агрегат не показывается при N < k учеников в группе (k≈5) — защита от вычисления отдельного ребёнка.
- Чем выше скоуп (министерство) — тем грубее гранулярность и строже обезличивание.
- Учитель видит **педагогические** агрегаты (где класс плывёт), не приватную аналитику психотипа per-child.
```

**Allowlist источников** — канон формулирует его двумя способами:
1. Allowlist **колонок** (инв. 82, механизм) — `DB:2674`: «Allowlist колонок
   `gov_ministry_school_stats_daily`/`gov_school_contingent_snapshots` — только
   числовые агрегаты/справочные ID, PII-колонок несовершеннолетнего нет».
2. Allowlist/denylist **источников** (инв. 80, механизм) — `DB:2672`:
   80а «query-scope guard — `gov_*`-агрегаты читают ТОЛЬКО school-scoped
   источники»; 80б — grep-тест периметра по перечню префиксов (denylist).
   Сам перечень — `DB:2595-2598` + `DELTA:144-149`.

`docs/03_Dev/Security_Design.md` слова «allowlist» использует только в
контексте CORS (`Security_Design.md:73`); к гос-контуру не относится.

### A.5 `org_regions` / `org_ministries`: есть ли DDL, где, в чьей волне

**Да, DDL обоих есть — это as-is-таблицы §3 «`org_` — организационная
структура» (`DB:338`), НЕ дельта волны.**

`org_regions` — `DB:340-352`, миграция названа:

```
#### `org_regions`
*(миграция `2026_06_17_000100_create_org_regions_table.php`, резолв `(new Region)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `code` | string(50), unique | — |
| `name` | string | — |
| `country` | string(50) | — |
| `ministry_id` | uuid?, index | → [[#org_ministries]]; FK добавлен ALTER `2026_06_17_000120_add_ministry_fk_to_org_regions_table.php` (nullOnDelete) — циклическая ссылка regions↔ministries |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |
```

`org_ministries` — `DB:354-365`:

```
#### `org_ministries`
*(миграция `2026_06_17_000110_create_org_ministries_table.php`, резолв `(new Ministry)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `name` | string | — |
| `region_id` | uuid?, index | → [[#org_regions]], nullOnDelete |
| `code` | string(50)?, unique | — |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |
```

Семантика уровней — `DP-10:31-34`: «`region_id NULL` = федеральный уровень,
задан = региональное министерство»; «(взаимный FK, вторая сторона
ALTER-миграцией)».

**Волна:** `DB:3015` — `W12a | idt_ministry_staff/org_school_ministry_history/gov_*
(§3.14) | W1 (as-is `org_ministries`/`org_schools`)`. То есть `org_regions`/
`org_ministries` — предпосылка (as-is/W1), а не содержимое W12a.
`MAP:51` при этом относит `org_ministries` к владению модуля `Government`
(«ИСКЛЮЧЕНИЯ … `org_ministries`, `org_school_ministry_history` → Government» —
`MAP:46`), а `org_regions` оставляет у `SchoolOrg` по умолчанию (явной строки
нет).

Потребители `org_regions` в каноне: `org_schools.region_id?` (`DB:430`),
`prg_programs.region_id` cascadeOnDelete (`DB:406`), `idt_student_profiles`/
прочие профили (`DB:361, 473, 553, 630, 801`), `kb_entries` scope-цепочка
(`DB:2784`, `plans/EDUFY-2/root/10_design/13_KNOWLEDGE_BASE.md:95,126,143,177`).

---

## B. WD-5 маркетплейс

Заголовок (`DB:2139`) и преамбула (`DB:2141-2143`) дословно:

```
### 3.19 Маркетплейс живых репетиторов `mkt_` (M15; волна EDUFY-2 P2.6/§K, DP-13)

Вход: `delta-schema-v2.md` §1.1 №14–19. Платформенный контур: `school_id` в
`mkt_` не существует (инв. 97, входит в периметр инв. 80 — §3.2 канона).
Покупатель — только взрослый (инв. 98); тарифные цифры — вне волны (D9).
```

### B.1 DDL дословно (6 таблиц)

#### `mkt_author_profiles` — профиль автора-репетитора (новая) — `DB:2145-2162`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `user_id` | uuid | → users, unique |
| `status` | string(20) = draft | draft/pending_verification/verified/suspended/archived |
| `display_name` | string | — |
| `bio` | text? | — |
| `subjects` | jsonb? | — |
| `verification` | jsonb? | состав — юр-пакет (вне волны) |
| `verified_by` | uuid? | → users |
| `verified_at` | timestamp? | — |
| `payout_details` | jsonb? | юр-схема — юр-пакет (вне волны) |
| `created_at`/`updated_at` | timestamp | — |

Дословно (`DB:2161-2162`): «Платформенное членство-роль (канон DP-09); reuse
`tut_registrations` отклонён (семантика покупателя, не поставщика).»
Индексы, кроме `user_id unique`, не объявлены.

#### `mkt_listings` — товарная обёртка курса (новая) — `DB:2164-2183`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `author_profile_id` | uuid | → mkt_author_profiles |
| `course_id` | uuid | → crs_courses (as-is), unique |
| `kind` | string(15) | recorded/live/hybrid |
| `price` | decimal(14,2)? | — |
| `currency` | char(3) = RUB | — |
| `commission_rate` | decimal(6,4)? | override; NULL = платформенный конфиг (значения — seed/config, вне волны) |
| `status` | string(15) = draft | draft/pending/published/hidden/withdrawn/removed |
| `age_from` | smallint? | — |
| `age_to` | smallint? | — |
| `published_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

Дословно (`DB:2181-2183`): «`index(status, published_at)`. Товарная обёртка
курса: «учебный объект ≠ товар» (донор Stepik/Udemy, RAG:✅ P1.7); каталожная
витрина — read-model поверх, не здесь.»

#### `mkt_submissions` — заявка на публикацию (новая) — `DB:2185-2207`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `listing_id` | uuid | → mkt_listings |
| `submitted_by` | uuid | → users |
| `status` | string(20) = submitted | submitted/prescreen/in_review/changes_requested/approved/rejected/withdrawn |
| `ai_task_id` | uuid? | → ai_tasks (AI-пре-скрин) |
| `reviewed_by` | uuid? | → users |
| `review_notes` | text? | — |
| `resolved_at` | timestamp? | — |
| `prescreen_verdict` | string(20)? | **additive, P3 `99_PROCESS_COVERAGE.md` §4 FSM-03 №2** — приоритизация очереди `in_review` (verdict сейчас только в payload `ai_tasks`, не индексируется) |
| `created_at`/`updated_at` | timestamp | — |

Дословно (`DB:2200-2207`):

```
`index(listing_id, created_at)` · `index(status)`. Частичный unique:
`unique(listing_id) WHERE status IN ('submitted','prescreen','in_review',
'changes_requested')`. FSM-объект для P3; премодерация обязательна (инв. 100).
**Отклонённый кандидат** (P6.2 решение, YAGNI): версионирование публикуемого
контента курса (снапшот/версия при `course.publish`, FSM-03 №1) — источник
помечает «на вырост, P6 решает» — не вводится (не введено конкретной DDL-
формы без владельческого решения); бесшовная ремодерация правок остаётся
кандидатом следующего прохода.
```

#### `mkt_purchases` — факт покупки (новая) — `DB:2209-2230`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `listing_id` | uuid | → mkt_listings |
| `buyer_id` | uuid | → users (взрослый, инв. 98) |
| `student_id` | uuid | → users (потребитель доступа) |
| `payment_id` | uuid? | → bil_payments |
| `amount` | decimal(14,2) | — |
| `currency` | char(3) = RUB | — |
| `commission_rate` | decimal(6,4) | фиксация ставки момента сделки (значение из конфига) |
| `commission_amount` | decimal(14,2) | — |
| `author_amount` | decimal(14,2) | — |
| `sale_channel` | string(20)? | organic/author_link/… |
| `status` | string(15) = pending | pending/paid/refunded/revoked |
| `paid_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

Дословно (`DB:2228-2230`): «`index(buyer_id)` · `index(student_id)` ·
`index(listing_id, paid_at)`. Разведение buyer/student — следствие детской
платформы; транзакционный слой — reuse `bil_invoices`/`bil_payments` без дельты.»

#### `mkt_live_sessions` — live-занятие (новая) — `DB:2232-2249`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `listing_id` | uuid | → mkt_listings |
| `author_profile_id` | uuid | → mkt_author_profiles |
| `title` | string? | — |
| `starts_at` | timestamp | — |
| `duration_minutes` | smallint? | — |
| `external_meeting` | jsonb? | провайдер внешний |
| `recording_file_id` | uuid? | → att_files (retention — §3.8) |
| `recording_required` | boolean = true | инв. 101 |
| `status` | string(15) = scheduled | scheduled/live/completed/cancelled |
| `created_at`/`updated_at` | timestamp | — |

Дословно (`DB:2248-2249`): «`index(listing_id, starts_at)`. Сущность-указатель,
НЕ пайплайн; запись обязательна при несовершеннолетних (донор Outschool,
RAG:✅ P1.7).»

#### `mkt_author_ledger` — append-only проводки автора (новая) — `DB:2251-2268`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `author_profile_id` | uuid | → mkt_author_profiles |
| `delta` | decimal(14,2) | — |
| `balance_after` | decimal(14,2) | — |
| `entry_type` | string(15) | sale_income/refund_reversal/payout/adjustment |
| `purchase_id` | uuid? | → mkt_purchases |
| `payout_reference` | jsonb? | — |
| `seq` | bigint | generated always as identity, unique |
| `comment` | string? | — |
| `created_at` | timestamp | — |

Дословно (`DB:2266-2268`): «`index(author_profile_id, created_at)`. Частичный
unique: `unique(purchase_id) WHERE entry_type='sale_income'`. Append-only по
образцу `bil_credit_entries` (инв. 2/99); кредитный леджер не reuse-ится
(другая валюта/держатели).»

#### Enum/морф/seed-дельты без DDL — `DB:2270-2273`

```
**Enum/морф/seed-дельты без DDL, применённые (delta-schema-v2 §1.3):** №24
`crs_courses.scope` +`author_marketplace` — §2 · №25 `mod_reports` морф-цель
+`mkt_listings` — §3.5 · №26 `idt_consents.type` +`marketplace_live_
participation` — §2.
```

`ConsentType` в каталоге enum'ов — `DB:2290` (несёт
`marketplace_live_participation` (P2 №26)).

### B.2 Инварианты 97–102 — тела дословно + механизм

Тела (§5, блок «DP-13 — маркетплейс §K», `DB:2640-2654`):

```
97. Маркетплейс — платформенный контур: `school_id` в `mkt_` не существует;
    входит в периметр инв. 80.
98. Покупатель (`mkt_purchases.buyer_id`) — только взрослый; доступ ребёнку
    (`student_id`) назначается покупателем.
99. Деньги маркетплейса — append-only (`mkt_author_ledger`);
    `commission_rate` фиксируется в момент оплаты (`mkt_purchases`).
100. Публикация — только через модерацию (`mkt_submissions`, премодерация —
     платформенный safety-минимум).
101. Live с несовершеннолетним — обязательная запись
     (`mkt_live_sessions.recording_required=true`) + consent
     `marketplace_live_participation`.
102. Снятие листинга не отменяет купленный доступ (исключение —
     safety-removal явным `mkt_purchases.status=revoked`).
```

Enforcement-реестр — `DB:2689-2694`:

| № | Механизм | Носитель (design-указание) | Строка |
|:-:|:--|:--|:--|
| 97 | линтер периметра | Grep-тест: ни одна миграция домена `mkt_*` не вводит колонку `school_id` | `DB:2689` |
| 98 | инвариант-тест схемы (сервис) | `mkt_purchases.buyer_id` — проверка роли «взрослый» сервисом создания покупки ДО INSERT | `DB:2690` |
| 99 | сервис + partial unique index (уже заложен §3.19) | `mkt_author_ledger(purchase_id) WHERE entry_type='sale_income'`; `commission_rate` копируется из `mkt_purchases` в момент оплаты, не пересчитывается | `DB:2691` |
| 100 | сервис + partial unique index (уже заложен §3.19) | `mkt_submissions(listing_id) WHERE status IN ('submitted','prescreen','in_review','changes_requested')`; переход `mkt_listings.status→published` только из `mkt_submissions.status=approved` | `DB:2692` |
| 101 | сервис | Создание/старт `mkt_live_sessions` с несовершеннолетним студентом проверяет `recording_required=true` И наличие `idt_consents(marketplace_live_participation)` ДО перехода в `live` | `DB:2693` |
| 102 | сервис | Снятие листинга (`mkt_listings.status→withdrawn/removed`) НЕ каскадирует в `mkt_purchases.status=revoked`; revoke — отдельное явное safety-removal действие | `DB:2694` |

Провизорные исходные номера MK-1..MK-6 — `DP-13:144-178` (историческая
нумерация, канон — 97–102, `DB:2567-2574`).

### B.3 FSM-03: состояния, рёбра, Guard/Policy/Action, AC

**Форма процесса (`FSM-03:19-30`):** «коммерческий цикл с модерацией и деньгами,
композиция ТРЁХ машин (канон композиции — `00_FSM_PATTERN.md` §5) — эталон этой
формы для тиражирования». Машины: `submission` = `mkt_submissions.status`;
`listing` = `mkt_listings.status`; `purchase` = `mkt_purchases.status`
(per-транзакция).

`crs_courses` машиной НЕ является (`FSM-03:32-35`).

**Границы (`FSM-03:37-47`):** верификация автора (`mkt_author_profiles.status`) —
отдельный контур класса FSM-20, «здесь фигурирует только Guard'ом»;
`mkt_live_sessions.status` — «операционный календарь поставки, не жизненный цикл
товара … машину волна не заводит».

**Акторы (`FSM-03:58-65`)** дословно по строкам:

| Актор | Откуда право | Участие |
|:--|:--|:--|
| Автор-репетитор | `mkt_author_profiles` (`status=verified`) — платформенное членство-роль | `send_to_moderation`, `resubmit`, `withdraw_submission`, `withdraw`, `relist`, `submit_update` |
| Платформенный модератор | платформенная роль (контур `mod_`) | `request_changes`, `approve`, `reject`, `hide`, `unhide`, `remove`, `revoke_access` |
| Система (агент/джоб) | `ai_agents.code=moderation` + вебхуки биллинга | `start_prescreen`, `queue_for_review`, `publish`, `return_to_draft`, `confirm_payment` |
| Покупатель | совершеннолетний `users` (инв. 98) | `purchase` |
| Платформенный админ (биллинг) | платформенная роль | `refund` |
| Школьные роли | — | НЕ участвуют: `mkt_` — платформенный контур без `school_id` (инв. 97) |

**Состояния submission (`FSM-03:69-79`):** `submitted`, `prescreen`, `in_review`,
`changes_requested` — нетерминальные; `approved`, `rejected`, `withdrawn` — терминальные.

**Состояния listing (`FSM-03:99-108`):** `draft`, `pending`, `published`
(+`published_at`), `hidden`, `withdrawn` — нетерминальные; `removed` — терминал.

**Состояния purchase (`FSM-03:127-134`):** `pending`, `paid` (+`paid_at`) —
нетерминальные; `refunded`, `revoked` — терминальные.

Топология рёбер (mermaid) — `FSM-03:81-97` (submission), `:110-125` (listing),
`:136-144` (purchase).

**Рёбра машины listing (`FSM-03:151-163`) — дословно:**

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `course.send_to_moderation` | `draft` → `pending` | листинг полон: `price`/`kind`/возрастной диапазон заданы, у `crs_courses` есть шаги; профиль автора листинга `mkt_author_profiles.status=verified`; НЕТ нетерминальной заявки листинга (частичный unique delta №16) | автор (владелец листинга) | создать `mkt_submissions(status=submitted)`; `ntf_` `category=moderation` модераторам |
| `course.publish` | `pending` → `published` | существует `mkt_submissions(listing_id, status=approved)`, созданная позже последнего `course.send_to_moderation` (инв. 100: публикация ЕДИНСТВЕННО из approved-заявки) | система (атомарно из `course.approve`) | `published_at`; включение в каталог (read-model поверх `mkt_listings` — DP-13 §2); `ntf_` `category=moderation` автору |
| `course.return_to_draft` | `pending` → `draft` | заявка листинга терминальна (`rejected`/`withdrawn`) | система (атомарно из `course.reject` / `course.withdraw_submission`) | — |
| `course.submit_update` | `published` → `pending` | как у `course.send_to_moderation` | автор | создать новую `mkt_submissions`; курс временно уходит с витрины на ремодерацию — явное решение (edge-case 2); `ntf_` `category=moderation` модераторам |
| `course.hide` | `published` → `hidden` | есть открытый `mod_reports(reportable=mkt_listings)` либо решение разбора (морф-цель — delta №25) | платформенный модератор | скрыть из каталога; доступ купивших сохраняется (инв. 102); `ntf_` `category=moderation` автору |
| `course.unhide` | `hidden` → `published` | — (решение человека по итогам разбора) | платформенный модератор | вернуть в каталог; `ntf_` `category=moderation` автору |
| `course.withdraw` | `published` → `withdrawn` | — | автор | снять с витрины; доступ купивших сохраняется (инв. 102); `ntf_` не рассылается |
| `course.relist` | `withdrawn` → `pending` | НЕТ нетерминальной заявки листинга | автор | создать новую `mkt_submissions` — повторная премодерация обязательна: содержимое могло измениться после снятия, safety-дефолт детской платформы |
| `course.remove` | `published \| hidden \| withdrawn` → `removed` | подтверждённое нарушение в разборе `mod_`-контура | платформенный модератор | снятие навсегда; отзыв доступов НЕ автоматический — явные `course.revoke_access` по каждой покупке при необходимости (инв. 102/55); `ntf_` `category=moderation` автору |

**Рёбра машины submission (`FSM-03:167-175`) — дословно:**

| Имя | from → to | Guard | Policy | Action |
|:--|:--|:--|:--|:--|
| `course.start_prescreen` | `submitted` → `prescreen` | — | система (модерационный джоб) | создать `ai_tasks(agent_code=moderation)` — паттерн канона §3.5; `ai_task_id` в заявку |
| `course.queue_for_review` | `prescreen` → `in_review` | `ai_tasks` заявки терминален (completed/failed) | система (по завершении ai_task) | приоритет очереди человека по verdict'у (hard_block-класс — первым); авто-отклонения НЕТ: премодерация = решение человека всегда (edge-case 3) |
| `course.request_changes` | `in_review` → `changes_requested` | — | платформенный модератор | `review_notes`; `ntf_` `category=moderation` автору |
| `course.resubmit` | `changes_requested` → `submitted` | — | автор | `ntf_` `category=moderation` модераторам |
| `course.approve` | `in_review` → `approved` | — | платформенный модератор | `reviewed_by`, `resolved_at`; атомарно fire `course.publish` (MK-цепочка инв. 100); `ntf_` `category=moderation` автору |
| `course.reject` | `in_review` → `rejected` | — | платформенный модератор | `review_notes`, `resolved_at`; атомарно fire `course.return_to_draft`; `ntf_` `category=moderation` автору |
| `course.withdraw_submission` | `submitted \| prescreen \| in_review \| changes_requested` → `withdrawn` | — | автор | `resolved_at`; атомарно fire `course.return_to_draft` |

**Рёбра машины purchase (`FSM-03:179-184`) — дословно:**

| Имя | from → to | Guard | Policy | Action |
|:--|:--|:--|:--|:--|
| `course.purchase` | `[*]` → `pending` | листинг сделки `status=published`; возраст `student_id` в диапазоне `age_from..age_to` листинга; для `kind ∈ {live, hybrid}` — активный `idt_consents(type=marketplace_live_participation)` ученика (инв. 101) | совершеннолетний покупатель (инв. 98: несовершеннолетний стороной сделки не бывает; проверка возраста ПОКУПАТЕЛЯ — Policy, возраст УЧЕНИКА — Guard) | создать `mkt_purchases(buyer_id, student_id, amount, commission_rate — фиксация ставки из конфига в момент сделки, инв. 99)` + `bil_invoices`/`bil_payments` (reuse as-is, DP-13 сц.5) |
| `course.confirm_payment` | `pending` → `paid` | связанный `bil_payments` успешен | система (вебхук платежа) | `paid_at`; проводка `mkt_author_ledger(entry_type=sale_income)` — ровно одна на покупку (частичный unique delta №19, инв. 99); выдать доступ ученику (`crs_progress`, reuse as-is); `ntf_` `category=billing` покупателю и автору |
| `course.refund` | `paid` → `refunded` | возврат по `bil_payments` подтверждён | платформенный админ (биллинг) | сторно-проводка `mkt_author_ledger(entry_type=refund_reversal)` (append-only, инв. 99); закрыть доступ ученика; `ntf_` `category=billing` сторонам |
| `course.revoke_access` | `paid` → `revoked` | подтверждённый safety-кейс в `mod_`-разборе | платформенный модератор | явный отзыв доступа (единственное исключение инв. 102; возврат денег — отдельной операцией `course.refund`-механики по решению платформы); `ntf_` `category=billing` покупателю |

**Edge-cases (`FSM-03:186-231`), 10 шт.** Несущие: №2 — правка опубликованного
курса уводит его с витрины, бесшовная ремодерация требует версионирования,
носителя нет → Delta-candidate №1; №3 — `hard_block` пре-скрина НЕ авто-reject;
№4 — приостановка автора не каскадирует на листинги (инв. 55); №8 — лимит
попыток подачи не вводится (anti-YAGNI); №9 — гонка «купил скрытое» исключена
чтением состояния листинга в транзакции сделки.

**AC (`FSM-03:262-287`) — дословно:**

```
- **AC-1 (happy-path).** Given листинг в `draft` с ценой/возрастом и
  verified-автором; When исполнены `course.send_to_moderation` →
  `course.start_prescreen` → `course.queue_for_review` → `course.approve`;
  Then заявка `approved`, листинг `published` c `published_at`, курс в
  каталоге, автору ушло `ntf_` `category=moderation`.
- **AC-2 (отказ Guard — публикация мимо модерации).** Given листинг `pending`
  без approved-заявки; When система пытается `course.publish`; Then Guard
  отклоняет (инв. 100), листинг остаётся `pending`.
- **AC-3 (отказ Guard — live без консента).** Given `published`-листинг
  `kind=live`; у ребёнка НЕТ активного `marketplace_live_participation`;
  When родитель исполняет `course.purchase`; Then Guard отклоняет с причиной
  (инв. 101), сделка не создаётся.
- **AC-4 (отказ Policy).** Given `published`-листинг; When `course.purchase`
  инициирует несовершеннолетний пользователь; Then Policy отклоняет
  (инв. 98), сделка не создаётся.
- **AC-5 (деньги).** Given сделка `pending` с зафиксированной
  `commission_rate`; When вебхук исполняет `course.confirm_payment`; Then
  ровно одна проводка `sale_income` в `mkt_author_ledger` (повторный вебхук
  идемпотентен — частичный unique), доступ `crs_progress` выдан, ставка в
  строке сделки не изменилась (инв. 99).
- **AC-6 (снятие не отменяет доступ).** Given `published`-листинг с
  оплаченными покупками; When автор исполняет `course.withdraw`; Then листинг
  вне каталога, все `paid`-покупки и `crs_progress` живы (инв. 102), новые
  `course.purchase` невозможны (Guard).
```

**Вердикт по статус-наборам (`FSM-03:248-253`):** `mkt_submissions` (7),
`mkt_listings` (6), `mkt_purchases` (4) — «подтверждены без изменений».

**Delta-candidates FSM-03 (`FSM-03:255-260`, дубль `99_PROCESS_COVERAGE.md:114-118`):**
№1 версионирование публикуемого контента (новая таблица, опционально);
№2 `mkt_submissions.+prescreen_verdict str(20)?` (additive nullable колонка).
№2 применён в §3.19 (`DB:2197`); №1 явно ОТКЛОНЁН P6.2 (`DB:2203-2207`).

Открытые вопросы FSM-03 — `FSM-03:289-294`: «(нет.)».

### B.4 DP-13: роли, деньги автора, комиссия, live-сессии, записи

**Рамка (`DP-13:27-34`):** «На вырост» = минимальный достаточный каркас;
«Тарифные цифры (проценты комиссий, цены) в проходе ЗАПРЕЩЕНЫ (D9) — колонки
денег проектируются, значения живут в seed/config … и решаются вне волны».

**Ниша (`DP-13:36-45`):** вердикт P1.7 позитивный; «прямого 1:1-донора нет»,
доноры по граням: комиссионная механика — Stepik (промо-ссылка автора →
сниженная ставка, органика → повышенная; ставки — конфиг, не схема);
верификация — Profi.ru; safety live с детьми — Outschool (обязательная запись,
хранение на стороне платформы).

**Identity (`DP-13:47-51`):** роль порождается членством; маркетплейс —
платформенный контур, `school_id` в домене не существует.

**Префикс (`DP-13:80-88`):** расширение `crs_` отклонено (учебное содержимое ≠
товарная плоскость), расширение `tut_` отклонено (подписочный B2C-контур
покупателя). «Tenancy: `school_id` в домене отсутствует … в министерские
агрегаты не входит (перекличка с изоляционным инвариантом контура §C — сверить
в P2.5 с DP-10)».

**Деньги автора (`DP-13:65`, сц.6):** «`bil_credit_entries` — append-only
ledger, НО это валюта AI-кредитов (ось B монетизации), смешивать рублёвые
расчёты автора с кредитным леджером нельзя (разные единицы, разные держатели,
инв. 6/46 заточены под ai_tasks). Паттерн переносим, таблица — нет».
Комиссия: «`commission_rate` — КОЛОНКА на покупке (фиксация ставки на момент
сделки), значение — seed/config вне волны (D9)»; канал привлечения —
`sale_channel`, «не цифрами».

**Live-сессии и записи (`DP-13:62`, сц.3):** `lsn_lessons` отклонена
(per-student сессия AI-контура, «групповое live-событие внешнего автора с N
слушателями в неё не ложится»); `mkt_live_sessions` — «сущность-указатель …
провайдер видео/записи внешний, у нас факт события + указатель на запись»;
запись — в `att_files` (retention там).
`DP-13:115-117`: «Посещаемость live-слушателей — таблица-кандидат будущей
детализации (P3/планы-потомки), «на вырост» не постулируется».

**MK-5 дословно (`DP-13:166-171`):**

```
- **MK-5. Live с несовершеннолетним — запись + consent.**
  `mkt_live_sessions.recording_required` не может быть `false`, если среди
  купивших доступ учеников есть несовершеннолетние (донор Outschool,
  RAG:✅ P1.7); продажа live-листинга ребёнку блокируется без активного
  `idt_consents(type=marketplace_live_participation)` этого ребёнка.
  Проверка — сервис продажи + сервис планирования сессии.
```

**`set_`-ключи (`DP-13:180-187`):** 0; «премодерация vs постмодерация» — НЕ
настройка; параметры комиссии/каналов — seed/config.

**Открытые вопросы DP-13 (`DP-13:189-209`):** 1) юр-схема расчётов с автором
(агентская схема/самозанятость/ИП, НДФЛ, состав `verification`/`payout_details`,
фискализация выплат) — юр-пакет; 2) канал общения автор↔семья (DM закрыт по
умолчанию) — адресат P4; 3) взрослый ученик как покупатель — возрастная
проверка аккаунта не спроектирована; 4) политика возвратов (refund-окно,
частичный возврат) — вне волны (D9).

### B.5 Стыки с чужими контурами

- **`bil_*`** — reuse без дельты: `mkt_purchases.payment_id? → bil_payments`
  (`DB:2217`); «транзакционный слой — reuse `bil_invoices`/`bil_payments` без
  дельты» (`DB:2229-2230`); в FSM-03 `course.purchase` создаёт
  `bil_invoices`/`bil_payments` (`FSM-03:181`), `course.confirm_payment`
  триггерится вебхуком `bil_payments` (`FSM-03:182`).
  `ROADMAP:54`: «W8 | Не затронута. Деньги маркетплейса — отдельный
  `mkt_author_ledger` (WD-5); транзакционный слой reuse … без дельты».
  `mkt_author_ledger` — по образцу `bil_credit_entries` (инв. 2/99, `DB:2267-2268`).
- **`mod_reports`** — морф-цель `+mkt_listings` (№25, `DB:2272`); карта связей
  `DB:3058`: «`mod_reports` | many-to-one (polymorphic) |
  `msg_messages`(было)/`soc_posts`/`soc_comments`/`users`/`mkt_listings`».
  Владелец — модуль `Moderation` (`MAP:54`, `MAP:223`).
- **`crs_courses`** — `mkt_listings.course_id → crs_courses (as-is), unique`
  (`DB:2170`); enum `scope +author_marketplace` (№24, `DB:2271`); доступ
  ученика — `crs_progress` as-is (`FSM-03:182`, `FSM-03:241`). Владелец
  таблицы — `Tutoring`, потребитель значения — `Marketplace` (`MAP:222`).
- **`ai_tasks` / пре-скрин** — `mkt_submissions.ai_task_id? → ai_tasks`
  (`DB:2193`); FSM-03 `course.start_prescreen` создаёт
  `ai_tasks(agent_code=moderation)` «паттерн канона §3.5» (`FSM-03:169`).
  `ROADMAP:53`: «W7 | Ревизовано точечно. AI-пре-скрин заявок маркетплейса
  (`mkt_submissions.ai_task_id`, №16 — потребитель WD-5)».
- **ModKit** — зависимость волны W12e: `DB:3019` «… | as-is `crs_courses`/
  `bil_payments`, пакет ModKit (prescreen)». `MAP:175`: ModKit — провайдер
  для `Moderation`, потребители «Social, Messenger, Marketplace — только через
  `PrescreenGate`». См. §C-WD-5 (расхождение с FSM-03).
- **statecraft** — `MAP:178`: FSM-адаптер, потребитель «Marketplace (FSM-03,
  submissions)».
- **Tariffler** — `MAP:180`: «Marketplace (комиссионный конфиг)».
- **`att_files`** — `mkt_live_sessions.recording_file_id?` (`DB:2243`,
  retention — §3.8).
- **`idt_consents`** — `marketplace_live_participation` (№26, `DB:2273`,
  `DB:2290`).
- **Зависимости плана-потомка `EDUFY-MARKET` (`CHILD:196`):** `EDUFY-SCHOOL`
  (Identity/consents №26); `EDUFY-BILLING` (reuse `bil_invoices`/`bil_payments`);
  `EDUFY-AI` (W7 `ai_tasks`); `EDUFY-COMMS` (Moderation: PrescreenGate, морф
  `mod_reports`); `Files`.
- **Волна (`DB:3019`):** `W12e | mkt_* (6 таблиц, §3.19) + additive as-is
  crs_courses.scope/idt_consents.type/mod_reports морф`.
- **`mod_reports` — НЕ упомянут в `DB` §3.5 как несущий `mkt_listings`?**
  проверено: морф зафиксирован в §3.19-хвосте (`DB:2271-2272`) и в §12
  (`DB:3058`).

---

## C. Расхождения канона

### WD-1. Порог k-анонимности k≥5: решён владельцем, но не внесён в БД-спеку

- **A (`ROADMAP:39`, `CHILD:179`, `CHILD:53`, `CHILD:184`,
  `plans/EDUFY-2/plan.md:124`, `plans/EDUFY-2/open-questions.md:66-77`,
  `plans/EDUFY-2/findings/P6-coverage-review.md:183`):** k≥5 — решённый вердикт
  владельца (D17), обязателен «для всех `gov_*`-агрегатов»;
  `open-questions.md:76-77` утверждает: «enforcement-точки OQ-5.2/5.3 — вход в
  P6 (**уже отражено enforcement-реестром 74–102**)».
- **B (`DB:2593-2608` + `DB:2664-2694`):** ни одного инварианта и ни одной
  строки enforcement-реестра про k-анонимность/подавление малых агрегатов НЕТ;
  инв. 82 говорит только про отсутствие PII-колонок, не про размер группы.
  grep по `DB` на `k-аноним|k-anon|k≥|подавлени` = 0.
- **C (`DP-10:194-198`, `DP-10:212-216`):** k-anonymity всё ещё числится как
  ОТКРЫТЫЙ вопрос и «кандидат БУДУЩЕГО платформенного ключа c
  `platform_minimum`»; ключ `set_` не заведён (счётчик 0).
- **Конфликт:** утверждение «уже отражено enforcement-реестром» ложно; носителя
  порога (колонка/`set_`-ключ/инвариант) в каноне схемы не существует.

### WD-2. `docs/03_Dev/Phase2_Design_Drafts.md` описывает другую модель гос-доступа

- **A (`Phase2_Design_Drafts.md:61`):** «Роли и `user_roles.scope_type` уже в
  Database_Schema: `super_admin | ministry_officer | school_director | teacher |
  student | parent`; scope = `school | class | ministry | platform`».
  `:70` — «`ministry_officer` | **регион** | обезличенные агрегаты по школам
  **региона**»; `:74` — «Агрегат не показывается при N < k учеников в группе (k≈5)».
- **B (`DP-10:89-110`, `DB:1725-1740`, `DB:2673`):** роль чиновника порождается
  членством `idt_ministry_staff`, назначается контекстно
  (`panelId='gov', contextType='ministry'`), permission-набор ⊆ `{gov.*.view}`;
  видимость — по **юрисдикции через `org_school_ministry_history`**, не по региону
  (`DB:2676`, инв. 84).
- **Конфликт:** (1) разный носитель роли (`user_roles.scope_type=ministry` vs
  членство + AzGuard-контекст); (2) разный принцип охвата (регион vs активная
  строка подчинения); (3) k≈5 против k≥5 против «нет порога» в §5 схемы.
  Смягчающее: документ помечен `draft/gated` (`Phase2_Design_Drafts.md:5-9,16-17`).

### WD-3. `BRD (Edufy).md` объявляет `ministry_officer` ролью в `user_roles`

- **A (`BRD (Edufy).md:35`):** «`ministry_officer` | Чиновник министерства (B2G,
  будущее) | `users` + `user_roles` (scope: ministry)»; `:39` и `:243` —
  «Роли реализованы через scoped RBAC: таблица `user_roles` (поля `role_id`,
  `scope_type`, `scope_id`) … Подробнее → [[Database_Schema (Edufy)]] §3».
- **B:** grep по `DB` на `user_roles` = 0 попаданий; в `DB` есть лишь
  упоминание «AzGuard» (`DB:118`). Таблицы `user_roles` в БД-спеке НЕТ.
- **B2 (`Security_Design.md:170-174`):** «9 актёров Concept §3 **не являются
  колонкой `users.role`** — роль порождается членством».
- **Конфликт:** BRD ссылается на несуществующую в спеке таблицу и на роль,
  которую канон DP-10 реализует иначе.

### WD-4. Строка матрицы видимости чиновника не внесена в канонический ACCESS

- **A (`DP-10:112-124`):** спроектирована строка «Чиновник министерства» как
  «расширение `04_ACCESS_MODEL.md` §3, по существующей легенде write/see».
- **B (`plans/EDUFY-2/root/10_design/04_ACCESS_MODEL.md`):** grep на
  `gov|минист` — 0 попаданий в матрице (`:119-156`); строки чиновника нет.
  То же в зеркале `docs/03_Dev/Security_Design.md:260-297` — строки нет,
  и `Security_Design.md:176-186` (таблица «Актёр → порождающее членство») не
  содержит чиновника/`idt_ministry_staff`.
- **Конфликт:** проектная дельта DP-10 не консолидирована в оба
  документа-эталона доступа; панель `gov` тоже отсутствует в перечне панелей
  (`04_ACCESS_MODEL.md:60-61, 95`: `app`/`admin`).

### WD-5. Пре-скрин заявок маркетплейса: ModKit vs `ai_tasks` — три версии

- **A (`DB:3019`):** зависимость W12e — «пакет **ModKit** (prescreen)».
- **B (`MAP:175`):** ModKit — провайдер `Moderation`; потребители «Social,
  Messenger, **Marketplace** — только через `PrescreenGate`».
- **C (`FSM-03:169`, `DB:2193`, `DP-13:63`):** пре-скрин заявки — создание
  `ai_tasks(agent_code=moderation)`, «паттерн канона §3.5»; ModKit/PrescreenGate
  в FSM-03 не упоминается ни разу.
- **D:** `plans/EDUFY-2/root/10_design/18_UGC_MODERATION.md` (спека модерации,
  владелец PrescreenGate) — grep на `mkt` = **0 попаданий**; маркетплейс в
  спеке модерации не покрыт вовсе.
- **Конфликт:** механизм пре-скрина заявок `mkt_submissions` в каноне описан
  двумя несовместимыми способами, а спека-владелец о маркетплейсе не знает.

### WD-6. M-нумерация §3.14/§3.19 сталкивается с картой модулей

- **A (`DB:1720`):** министерский контур помечен «(M11…)»; `DB:1826` — секции
  «(M12…)»; `DB:1953` — переходы «(M13…)»; `DB:2070` — координаторы «(M14…)»;
  `DB:2139` — маркетплейс «(M15…)».
- **B (`MAP:60`):** `M11` = `Library`; `MAP:284`: «M11 Library · M12
  ContentStudio»; `MAP:56`: `M13` = `Tutoring` (video-расширение);
  `MAP:51` и `MAP:57`: Government и Marketplace — «**вне M-нумерации**»
  (`MAP:50` — Clubs «в M-нумерацию не входит»).
- **Конфликт:** M11/M12/M13 в §3.14–§3.16 обозначают другие домены, чем в карте
  модулей; M14/M15 в карте не существуют.

### WD-7. Раздел §3.18 отсутствует — разрыв нумерации

- `DB` содержит §3.17 (`DB:2070`) и сразу §3.19 (`DB:2139`); grep на «3.18» = 0.
- **Конфликт:** маркетплейс адресуется как «§3.19» во всём каноне
  (`DB:2691-2692`, `DB:3019`), но между §3.17 и §3.19 в документе пусто —
  либо потерян раздел, либо нумерация сдвинута сознательно без пометки.

### WD-8. `gov_*`/`mkt_*` отсутствуют в §6 и §9 волн (числятся только в §11)

- **A (задание/ожидание):** волны W12a/W12e ищутся в §6/§9.
- **B:** §6 «Волны миграций» (`DB:2696-2721`) содержит только W1–W9, grep на
  `gov_|mkt_` внутри = 0; §9 (`DB:2759+`) — контент-движок W10/W11, `gov_`/`mkt_`
  нет. Реальное место — **§11 «Волна миграций EDUFY-2»** (`DB:3007-3025`,
  строки W12a `DB:3015`, W12e `DB:3019`); карта связей — **§12**
  (`DB:3027-3063`, строки `DB:3036-3039` для gov, `DB:3052-3058` для mkt).
- **Конфликт:** §6 объявляет себя реестром волн, но полный порядок реализации
  расщеплён между §6/§9/§11 без сквозного индекса; §6 «Топологическая проверка
  (P4.2)» (`DB:2713-2721`) не покрывает таблицы W12.

### WD-9. Источники `gov_ministry_school_stats_daily` названы по-разному

- **A (`DP-10:139`):** «источники — ТОЛЬКО school-scoped `jrn_`/`idt_`-агрегаты
  школ юрисдикции на дату (по D-2)».
- **B (`DB:1774-1776`):** «источники — ТОЛЬКО school-scoped агрегаты школ
  юрисдикции на дату (по `org_school_ministry_history`)» — без указания префиксов.
- **C (`CHILD:182`, `ROADMAP:55`):** «`gov_ministry_school_stats_daily`
  агрегирует **состав директорской витрины**» / «директорская витрина — источник
  `gov_*`-агрегатов WD-3»; при этом `DP-10:70` явно запрещает reuse директорской
  витрины: «отдавать её министерству as-is = утечка управленческого контура школы»
  и требует «НЕ reuse директорской витрины».
- **Конфликт:** roadmap называет `jrn_school_analytics_daily` источником, DP-10
  называет её недопустимым источником «as-is»; допустимое подмножество колонок
  нигде не зафиксировано формально (только прозой «состав УЖЕ», `DP-10:139`).

### WD-10. Поля/таблицы, которые канон СЧИТАЕТ существующими, но DDL которых НЕТ

1. **`user_roles`** — `BRD (Edufy).md:35-39,243` и
   `Phase2_Design_Drafts.md:61` ссылаются как на существующую таблицу в
   `Database_Schema §3`; DDL в `DB` отсутствует (grep = 0).
2. **`b2b_contracts` / `b2b_contracts.seats`** — `Phase2_Design_Drafts.md:78-82`,
   `:90` («Таблицы-заглушки уже в Database_Schema: `subscriptions` (B2C),
   `b2b_contracts` (B2B), `invoices`»); в `DB` этих имён нет.
3. **Порог k / `set_`-ключ подавления агрегатов** — обязателен по `CHILD:179`
   («k≥5 для всех `gov_*`-агрегатов»), носителя (колонка/ключ/инвариант) нет
   (`DP-10:192` — «Новых ключей нет (счётчик: 0)»).
4. **`gov.*.view` / `gov.exports.generate`** — permission-кейсы, на которых
   стоит инв. 81 (`DB:2599`, `DB:2673`, `DP-10:162-167`); каталога permissions
   в каноне нет (`plans/EDUFY-2/phases/P2.md:65` — «каталог permissions (код)»
   явно вне scope).
5. **Панель `gov`** — объявлена «четвёртой» (`DP-10:99-103`), в
   `04_ACCESS_MODEL.md:60-61,95` перечня панелей с `gov` нет.
6. **Таблица версий публикуемого контента курса** — FSM-03 Delta-candidate №1
   (`FSM-03:259`), edge-case 2 на неё опирается (`FSM-03:193-197`); ОТКЛОНЕНА
   P6.2 (`DB:2203-2207`) — то есть edge-case 2 остаётся без носителя сознательно.
7. **Посещаемость live-слушателей** — `DP-13:115-117` фиксирует отсутствие
   таблицы; при этом инв. 101 требует проверки «среди купивших доступ учеников
   есть несовершеннолетние» (`DP-13:167-168`) — состав участников live-сессии
   выводится косвенно из `mkt_purchases`, отдельной сущности нет.
8. **FSM `mkt_author_profiles.status`** — 5 значений объявлены (`DB:2151`),
   машина «отдельный процессный контур класса FSM-20 … здесь фигурирует только
   Guard'ом» (`FSM-03:38-40`); спеки этой машины в `processes/` нет.
9. **Морф-цель `ai_tasks.subject` для `mkt_submissions`** — перечень морфа
   (`DB:1555`) — `jrn_submissions/lsn_lessons/tch_reports/soc_posts/mod_reports/
   msg_messages…` — `mkt_submissions` не содержит. Связь заявка↔задача идёт
   обратной ссылкой `mkt_submissions.ai_task_id` (`DB:2193`), поэтому дыры в
   схеме нет, НО частичный unique `ai_tasks(agent_code, subject_type,
   subject_id) WHERE нетерминален` (`DB:1557`, `DB:2706`, инв. DP-06 D-3) на
   пре-скрин заявок маркетплейса не распространяется — идемпотентность
   `course.start_prescreen` (`FSM-03:169`) носителя не имеет.
   *(Сам агент `moderation` в реестре есть — `07_AI_AGENTS_REGISTRY.md:47, §2.5`;
   его отсутствие в §9.3 `DB:2816-2822` корректно — там только контент-агенты.)*

---

## D. Отрицательные результаты (искал — не нашёл)

1. **`docs/03_Dev/Legal_Compliance.md`** — ни слова про гос-отчётность, ОО-1,
   Росстат, ФГИС, министерство, маркетплейс, самозанятых, запись занятий:
   grep на `ОО-1|ОО-2|минист|Росстат|ФГИС|маркетплейс|репетитор|самозанят|mkt_|gov_|комисси|recording` = 0
   попаданий (файл 182 строки, разделы `:30-176`). Единственные смежные строки —
   ФЗ-242 локализация (`:35`, `:114`).
2. **`docs/03_Dev/API_Endpoints (Edufy).md`** — ни одного эндпоинта `gov`/`mkt`:
   grep на `gov|минист|mkt|маркетплейс|репетитор|курс|маркет` = 0 (файл 226 строк,
   разделы §1–§7, `:19-216`).
3. **`docs/03_Dev/design/19_MODULE_MAP.md`** — такого пути НЕ существует
   (`docs/03_Dev/design/` — нет директории). Реальный файл —
   `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`.
4. **k-анонимность в `docs/03_Dev/Security_Design.md`** — отсутствует:
   grep на `k-аноним|k-anon|k≥|аноним|подавлен` даёт единственное попадание
   `:28` («Агрегированные метрики, анонимная аналитика | Доступ только внутри»),
   без порога и без связи с гос-контуром.
5. **Гос-витрины / изоляция репетиторского контура в `Security_Design.md`** —
   отсутствуют: grep на `gov_|минист|mkt_|маркетплейс` = 0 (кроме слова
   «репетитор» в общем контексте ролей, `:173`, `:178`, `:401`).
6. **Allowlist источников гос-агрегатов в `Security_Design.md`** — отсутствует:
   единственный `allowlist` — CORS (`:73`).
7. **`docs/03_Dev/Glossary.md`** — нет строк для префиксов `gov_` и `mkt_`
   в таблице префиксов (`:165` покрывает только `org_` as-is); grep на
   `gov|mkt|минист|маркетплейс` в файле = 0 значимых попаданий.
8. **`plans/EDUFY-2/root/10_design/12_MONETIZATION.md`** — grep на
   `комисси|маркетплейс|mkt` = **0**. Ставка комиссии, refund-окно и любые
   тарифные значения маркетплейса в каноне монетизации отсутствуют
   (при том что `DP-13:186` ссылается на «принцип 3 `12_MONETIZATION.md` §0»).
9. **`plans/EDUFY-2/root/10_design/18_UGC_MODERATION.md`** — grep на `mkt` = **0**:
   спека единого модерационного контура не содержит маркетплейса, хотя
   `MAP:175` объявляет Marketplace потребителем PrescreenGate.
10. **`plans/EDUFY-2/root/10_design/04_ACCESS_MODEL.md`** — нет строки чиновника,
    нет панели `gov`, нет `idt_ministry_staff`: grep на `gov|минист` = 0.
11. **DDL `org_regions` в дельте волны** — НЕ найдено, потому что таблица
    as-is: DDL есть в `DB:340-352` (as-is-раздел §3 `org_`), в W12a она —
    только предпосылка (`DB:3015`). Отдельной «дельты `org_regions`» волна не
    содержит; `MAP` владельца `org_regions` явно не назначает.
12. **Числовое значение ставки комиссии** — нигде: `commission_rate` всюду
    только колонка (`DB:2174`, `DB:2220`, `DP-13:97,109`), значение «seed/config,
    вне волны (D9)» (`DB:2174`, `DP-13:31-33`, `ROADMAP:41`).
13. **Срок хранения записи live-занятия** — нет: `recording_file_id → att_files
    (retention — §3.8)` (`DB:2243`) отсылает к общему файловому контуру,
    маркетплейс-специфичного retention не задано; в `DB` §3.8 (`DB:1528+`)
    `mkt_` не упомянут.
14. **Возрастной порог «взрослый»** — число не задано: инв. 98 говорит
    «только взрослый» (`DB:2644`), enforcement — «проверка роли «взрослый»
    сервисом» (`DB:2690`); `DP-13:201-205` фиксирует, что «возрастная проверка
    аккаунта платформой не спроектирована».
15. **FSM смены подчинения школы министерству** — не спроектирована:
    `DP-10:228-231` — «FSM-кандидаты для P3 (handoff)»; в
    `plans/EDUFY-2/root/10_design/processes/` файла нет (FSM-01..10, 20, 21).
16. **FSM машины `mkt_live_sessions`** — не заводится сознательно
    (`FSM-03:44-47`).
17. **`gov_`-эндпоинты/экспортные джобы ФГИС** — «интеграционный контур вне
    волны» (`DP-10:144-145`), структур нет.
18. **Иерархия министерств (`parent_ministry_id`)** — сознательно не
    постулируется (`DP-10:142-143`, `DP-10:217-222`).
19. **`user_roles` / `b2b_contracts` в `Database_Schema`** — grep = 0
    (см. §C-WD-10 п.1–2).
20. **Строка `org_regions` в реестре владельцев модулей** (`MAP:204-224`) —
    отсутствует; в списке владения `SchoolOrg` (`MAP:46`) `org_regions` явно
    не назван, попадает под «`org_*` (ядро)» по умолчанию.
