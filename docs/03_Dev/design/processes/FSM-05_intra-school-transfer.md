---
tags: [edufy, design, fsm, statecraft, intra-school-transfer, process-spec]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P3.2
process: class_transfer
moved-from: plans/EDUFY-2/root/10_design/processes/FSM-05_intra-school-transfer.md
---

# FSM-05 — Перевод внутри школы: класс/параллель/подгруппа (`class_transfer`)

## 1. Контекст процесса

Смена класса/параллели ученика внутри ОДНОЙ школы (комплектование, конфликт,
коррекция) + смена предметной подгруппы (`org_class_groups` — язык/уровень/
электив). Slug — `class_transfer` (не `transfer` — во избежание коллизии с
кросс-школьным FSM-02). Покрыт §B т.6 as-is каноном (DP-12 §5 №«зачисление/
перевод класса внутри школы» — «покрыт: да»; findings P1.1 №4 — «перевод в
другой класс/секцию внутри школы», СГО/PowerSchool/IC/Canvas/ClassDojo,
RAG:✅), эта FSM формализует рёбра/guard'ы/роли поверх готовой структуры
(инв. 9), не вводит новых состояний членства.

**Форма процесса:** линейный онбординг того же семейства, что FSM-01, но
на ДВУХ независимых машинах одного процесса (класс + подгруппа) — эталон
композиции машин из `00_FSM_PATTERN.md` §5 (прецедент FSM-03).

**Границы с соседними FSM:**
- перевод МЕЖДУ школами — `FSM-02` (`transfer.*`); целевой класс этой FSM
  обязан быть той же школы (Guard `request`);
- выбытие из школы — `FSM-04`; закрытие класс-строки этим процессом НЕ
  означает выбытие из школы (школьная строка `idt_school_enrollments` не
  трогается вовсе);
- назначение класса ВПЕРВЫЕ при зачислении — Action `enrollment.activate`
  (`FSM-01`), не эта FSM (здесь — только смена УЖЕ существующего членства);
- назначение класса приёмнику после `transfer.complete` (FSM-02
  edge-case 9) — эта FSM (`class_transfer.request`, `[*]` = состояние
  «класс не назначен», допустимо as-is per инв. 91: школа без класса
  легальна).

**Носители состояния (две машины одного процесса, §5 паттерна):**
- Машина «класс»: `idt_student_enrollments` (класс-зерно, close+open,
  инв. 9);
- Машина «подгруппа»: `org_class_group_members` (простая таблица
  присутствия, БЕЗ статусной колонки — смена группы = DELETE старой
  строки + INSERT новой в одной транзакции; см. §6).

**Источники:** DP-01 (`domains/DP-01_identity-settings.md`) §2.1 (FSM
класс-членства, инв. 9 — as-is каркас, эта FSM добавляет роли/guard'ы/
рёбра поверх); DP-02 (`domains/DP-02_org-schedule.md`) D-3/D-4 (`org_class_
groups`/`org_class_group_members`), §5.2 (дизъюнктность подгрупп —
правило приложения); `02_DATA_MODEL.md` §3.1; findings
`P1-platform-process-inventory.md` №4 (RAG:✅: Canvas «move between
sections», ClassDojo — ученик в N классов Directory), №15 (RAG:✅
ClassDojo — intra-school, не multi-org); инварианты 9 (канон), 91
(`root/delta-schema-v2.md` §2).

## 2. Роли / акторы

| Актор | Откуда право (канон ACCESS §1) | Участие |
|:--|:--|:--|
| Родитель | подтверждённый `idt_parent_links` к ученику | инициирует запрос (`class_transfer.request`) по обращению (конфликт, пожелание); отзывает (`class_transfer.cancel`) |
| Школьный админ / секретарь | `idt_school_staff` школы | ведёт процесс: `request` (school-initiated — комплектование, коррекция параллели), `approve`, `execute`, `cancel` |
| Классный руководитель (донор/приёмник) | `org_classes.homeroom_staff_id` | согласование по существу (внутришкольно, вне FSM — платформа фиксирует решение админа) |
| Учитель-предметник подгруппы | `idt_class_subjects` (ведёт `class_subject_id` с `group_id`) | инициирует/исполняет `class_transfer.reassign_group` (машина «подгруппа») |

## 3. Состояния

### 3.1 Машина «класс» (носитель — `idt_student_enrollments`, класс-зерно)

| State | Носитель | Семантика | Терминал |
|:--|:--|:--|:--|
| `enrolled` | активная класс-строка (`is_active=true`) текущего класса | ученик в текущем классе | нет |
| `requested` | носителя нет → Delta-candidate №1 | запрос на перевод подан (родитель/школа), решение не принято | нет |
| `approved` | носителя нет → Delta-candidate №1 | целевой класс согласован, старая строка ещё активна | нет |
| `reassigned` | новая класс-строка активна (`class_id=target`); старая закрыта (`left_reason=class_transfer`) | перевод исполнен | **да** |
| `cancelled` | носителя нет → Delta-candidate №1 | запрос отклонён/отозван, класс не менялся | **да** |

```mermaid
stateDiagram-v2
  [*] --> requested: class_transfer.request
  requested --> approved: class_transfer.approve
  approved --> reassigned: class_transfer.execute
  requested --> cancelled: class_transfer.cancel
  approved --> cancelled: class_transfer.cancel
  reassigned --> [*]
  cancelled --> [*]
```

Начальное `[*]` = состояние `enrolled` (штатное членство в текущем классе,
вне этой машины по семантике — прецедент FSM-04 §3).

### 3.2 Машина «подгруппа» (носитель — `org_class_group_members`, простая таблица присутствия)

| State | Носитель | Семантика | Терминал |
|:--|:--|:--|:--|
| `unassigned` | строки `org_class_group_members` для (student, kind) текущего класса нет | ученик не назначен в подгруппу этого `kind` в текущем классе | нет (не процесс завершения, а ongoing-статус — прецедент `idt_consents` DP-01 §2.2) |
| `assigned` | строка `org_class_group_members(group_id, student_id)` существует, `group.class_id` = текущий класс ученика | ученик состоит в конкретной подгруппе | нет |

```mermaid
stateDiagram-v2
  [*] --> assigned: class_transfer.assign_group
  assigned --> assigned: class_transfer.reassign_group
  assigned --> unassigned: class_transfer.unassign_group
  unassigned --> assigned: class_transfer.assign_group
```

Машина «подгруппа» не имеет терминала в классическом смысле (как
`idt_consents`-FSM DP-01 §2.2) — она живёт весь период членства ученика в
классе; синхронизация с машиной «класс» — только через Action (§5).

## 4. Рёбра

### 4.1 Машина «класс»

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `class_transfer.request` | `enrolled` → `requested` | активная класс-строка существует; целевой класс `org_classes` той же школы (`school_id` совпадает — граница с FSM-02), `is_active=true` | родитель (по обращению); школьный админ/секретарь (комплектование) | создать Delta-candidate №1 (`initiator`, `target_class_id`, `reason?`); `ntf_` `category=schedule` школьному админу/классному руководителю |
| `class_transfer.approve` | `requested` → `approved` | целевой класс всё ещё `is_active=true`, того же `academic_year_id`, что текущий (комбинация с rollover — вне scope, DP-01 сц.10) | школьный админ/секретарь (комплектование — её компетенция; внутришкольное согласование классных руководителей — вне FSM) | зафиксировать `target_class_id`, `reason`; `ntf_` `category=schedule` родителю |
| `class_transfer.execute` | `approved` → `reassigned` | старая класс-строка ещё `is_active=true` | школьный админ/секретарь | close старую класс-строку (`left_reason=class_transfer`, инв. 9); open новую (`class_id=target`, `enrolled_at=today`); Action инициирует `class_transfer.unassign_group` для всех активных подгрупп старого класса по имени (§5 паттерна — атомарно, синхронизация машин); `ntf_` `category=schedule` родителю/классному руководителю обоих классов |
| `class_transfer.cancel` | `requested \| approved` → `cancelled` | — | инициатор (родитель); школьный админ | `ntf_` `category=schedule` второй стороне |

### 4.2 Машина «подгруппа»

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `class_transfer.assign_group` | `unassigned` → `assigned` | целевая группа `org_class_groups.is_active=true`, `group.class_id` = текущий класс ученика (машина «класс» уже в `enrolled`/`reassigned`); НЕТ активной строки того же `kind` для этого ученика в этом классе (дизъюнктность, DP-02 §5.2 — правило приложения, enforced здесь Guard'ом) | учитель-предметник группы; школьный админ/секретарь | INSERT `org_class_group_members(group_id, student_id)`; `ntf_` `category=schedule` родителю |
| `class_transfer.reassign_group` | `assigned` → `assigned` | целевая группа `.is_active=true`, того же `class_id` и `kind`, что текущая (замена внутри одного разреза — переход между `kind` моделируется `unassign_group`+`assign_group`, не этим ребром) | учитель-предметник (донор ИЛИ приёмник группы); школьный админ/секретарь | атомарно DELETE старой строки `org_class_group_members` + INSERT новой; `ntf_` `category=schedule` родителю |
| `class_transfer.unassign_group` | `assigned` → `unassigned` | — | школьный админ/секретарь; учитель-предметник; системно (Action `execute` машины «класс») | DELETE строки `org_class_group_members`; `ntf_` не рассылается при системном вызове (часть перевода класса — уведомление уже ушло от `class_transfer.execute`) |

## 5. Edge-cases

1. **Ребёнок ОДНОВРЕМЕННО в 2+ школах (§A т.3) — обязательный прогон
   против identity-модели P2.** Ученик активен в школах A и B; перевод
   класса в школе A исполняется штатно — Guard'ы обеих машин скоуплены
   текущей класс-строкой (и её школой), членства школы B не существует в
   зоне видимости процесса (инв. 74/91: класс-зерно ⊂ школьное зерно
   ОДНОЙ школы). **Вердикт: identity-модель P2 выдерживает; процесс
   внутришкольный по конструкции, D5 не затронут.**
2. **Смена параллели (не только класса той же параллели)** — топологически
   идентично смене класса: `target_class_id` любой активный класс ТОЙ ЖЕ
   школы независимо от `grade`; смена параллели ВВЕРХ (перепрыгнуть класс)
   или ВНИЗ (коррекция, ретеншн-подобный случай) не требует отдельного
   ребра — `org_classes.grade` двух смежных строк читается производно
   (прецедент DP-12 сц.6 «повторный год — вывод, не флаг»), топологию не
   меняет.
3. **Смена подгруппы БЕЗ смены класса** (например, смена группы
   иностранного языка внутри того же 7Б) — только машина «подгруппа»:
   `class_transfer.reassign_group`, машина «класс» не вовлечена (Guard
   `reassign_group` не требует активного процесса машины «класс»). Покрыт
   рёбрами as-is.
4. **Смена класса БЕЗ активных подгрупп** (ученик не был назначен ни в
   одну группу — например, элективы ещё не распределены) — Action
   `execute` не порождает `unassign_group` (нечего снимать), `assign_group`
   в новом классе — отдельный процесс по готовности (не shortcut, канон §6
   паттерна). Дыры нет.
5. **Целевые подгруппы нового класса не существуют/не распределены к
   моменту `execute`** — машина «подгруппа» остаётся `unassigned` до
   отдельного `assign_group`; ученик числится в классе, в предметных
   ростерах подгрупп — нет (прецедент FSM-02 edge-case 9 «класс числится
   без ростера»).
6. **Дизъюнктность подгрупп нарушена запросом** (ученик уже в группе
   `kind=language` этого класса, пытаются `assign_group` в ДРУГУЮ группу
   того же `kind` без предварительного `unassign_group`) — Guard
   `assign_group` отклоняет (правило DP-02 §5.2 enforced здесь Guard'ом,
   не оставлено на приложение молча); корректный путь —
   `unassign_group → assign_group` или единое ребро `reassign_group`
   (для замены внутри одного `kind`).
7. **Комбинация с межгодовым rollover (DP-01 сц.10)** — массовый
   класс-close+open нового года — механизм DP-01, НЕ эта FSM; если внутри
   рабочего перевода задет rollover-период (`academic_year_id` целевого ≠
   текущего), Guard `approve` блокирует (комбинация вне scope, ссылка по
   имени на механизм DP-01, новая топология не вводится).
8. **Одномоментное оформление** (админ переводит и сразу распределяет по
   группам за один сеанс UI) — последовательный fire `request → approve →
   execute → assign_group` одной сессией; shortcut-ребро `[*] →
   reassigned` НЕ вводится (канон §6 паттерна, прецедент FSM-01
   edge-case 8).

## 6. Данные

| Элемент | Носитель | Источник канона |
|:--|:--|:--|
| Класс-строка (текущая/новая) | `idt_student_enrollments`: close+open, `left_reason=class_transfer` | `02_DATA_MODEL.md` §1 (as-is); delta-schema §1.2 №22 (DP-12 D-4) |
| Подгруппа | `org_class_group_members(group_id, student_id)` — БЕЗ статуса/истории (as-is простая таблица присутствия, DP-02 D-4); смена = DELETE+INSERT в транзакции | `02_DATA_MODEL.md` §3.1 |
| Дизъюнктность подгрупп (1 группа на `kind` в классе) | правило приложения (DP-02 §5.2), enforced Guard'ом этой FSM, НЕ DB-constraint | DP-02 §5.2 |
| Уведомления | `ntf_preferences.category=schedule` (расписание/состав класса — не членство в школе, отличие от FSM-01/02/04) | канон §3.9 |
| Аудит | `audit_log` | канон §1 |

Вердикт по провизорным enum'ам: `ClassEnrollmentLeftReason` уже несёт
значение `class_transfer` (delta-schema §5, DP-12 D-4) — этому процессу
достаточно as-is, новых значений не требуется.

## 7. Delta-candidates (для P6)

| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | Координатор внутришкольного перевода (минимально: `student_id`, `from_class_id`, `to_class_id`, `status`, `initiated_by`, `reason?`, `requested_at`, `resolved_at?`) | Состояния `requested`/`approved` (запрос подан/согласован, класс-строка ещё старая) не имеют носителя — прецедент FSM-01 `approved`/FSM-04 `requested` | additive новая таблица |
| 2 | `org_class_group_members.+history` (append-only лог смен подгруппы) | Сейчас DELETE+INSERT не оставляет истории «был в группе X до даты D» — только `audit_log` (текстовый, не структурный); если понадобится отчётность по составу подгрупп прошлых периодов — носителя нет | additive новая таблица (только при подтверждённой потребности — сейчас `audit_log` достаточен, deletion-test не пройден однозначно, фиксируется как кандидат «на вырост») |

## 8. AC (Given / When / Then)

- **AC-1 (happy-path, смена класса).** Given ученик активен в 7Б школы A;
  When школа исполняет `request(target=7В) → approve → execute`; Then
  класс-строка 7Б закрыта (`left_reason=class_transfer`), класс-строка 7В
  открыта, родителю ушло `ntf_` `category=schedule`.
- **AC-2 (happy-path, смена подгруппы).** Given ученик в группе английского
  A1 класса 7Б; When учитель исполняет
  `reassign_group(target=группа B1 того же класса)`; Then старая строка
  `org_class_group_members` удалена, новая создана, ученик числится в B1.
- **AC-3 (отказ Guard — дизъюнктность).** Given ученик уже в группе
  `kind=language` класса; When исполняется `assign_group` в ДРУГУЮ группу
  того же `kind` без предварительного `unassign_group`; Then Guard
  отклоняет (edge-case 6), членство не создаётся.
- **AC-4 (отказ Policy).** Given запрос перевода класса в `requested`
  школы A; When `class_transfer.approve` пытается исполнить админ школы B;
  Then Policy отклоняет (не член `idt_school_staff` школы A), состояние не
  меняется.
- **AC-5 (multi-school независимость).** Given ученик активен в школах A и
  B; When в школе A исполняется полный цикл `class_transfer.*`; Then
  членство/подгруппы школы B не затронуты ни одним полем (инв. 74/91).

## 9. Открытые вопросы

— (нет. Комбинация с rollover DP-01 сц.10 разобрана edge-case 7 (Guard
блокирует пересечение с межгодовым механизмом, новых структур не вводит);
Delta-candidate №2 (история подгрупп) — явно помечен «на вырост», не
блокирует закрытие item'а.)

## 10. Отметки чек-листа самопроверки (`00_FSM_PATTERN.md` §7)

| # | Проверка | Отметка |
|:-:|:--|:--|
| 1 | 10 канонических секций в порядке | ✅ |
| 2 | Уникальные имена рёбер `class_transfer.<verb>` (единый неймспейс на обе машины) | ✅ (request/approve/execute/cancel/assign_group/reassign_group/unassign_group) |
| 3 | Guard без акторов/ролей | ✅ |
| 4 | Policy не дублирует топологию/Guard | ✅ |
| 5 | Каждое состояние — носитель или Delta-candidate | ✅ (сверка §3↔§6↔§7, обе машины) |
| 6 | Каждое ребро с побочным эффектом — Action явно (вкл. `ntf_`) | ✅ |
| 7 | Mermaid синхронен таблицам (обе диаграммы) | ✅ |
| 8 | Терминалы помечены; из каждого состояния достижим терминал (машина «подгруппа» — ongoing, без терминала по конструкции, прецедент `idt_consents`) | ✅ |
| 9 | Multi-school прогон в Edge-cases | ✅ (edge-case 1) |
| 10 | Комбинации — ссылки по именам (FSM-01/FSM-02/DP-01 rollover), без вложенных FSM | ✅ (edge-case 7) |
| 11 | ≥3 AC, happy-path + отказ Guard + отказ Policy | ✅ (5 AC) |
| 12 | Несущие внешние факты — RAG:✅ либо [UNVERIFIED] | ✅ |
| 13 | Маркеров-заглушек 0 | ✅ |
| 14 | Судьбы данных сверены (DP-12 §2.3 не покрывает внутришкольный перевод — матрица там о кросс-школьном; здесь судьбы решены прямо в Action `execute`/§6); канон схемы не правился | ✅ |
