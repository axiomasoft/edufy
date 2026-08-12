---
plan: 2026.08.06-EDUFY-BUILD
phase: P6
layer: 1 (findings — сырьё)
kind: recon-канона (READ-ONLY)
date: 2026-08-06
actor: Explore/general-purpose (opus), read-only
sources:
  - "plans/EDUFY-2/root/10_design/processes/00_FSM_PATTERN.md" (полностью, 204 стр.)
  - "plans/EDUFY-2/root/10_design/processes/FSM-02_school-transfer.md" (полностью)
  - "plans/EDUFY-2/root/10_design/processes/FSM-04_student-expulsion.md" (полностью)
  - "plans/EDUFY-2/root/10_design/processes/FSM-05_intra-school-transfer.md" (полностью)
  - "plans/EDUFY-2/root/10_design/processes/FSM-07_city-relocation.md" (полностью)
  - "plans/EDUFY-2/root/10_design/processes/FSM-08_academic-leave.md" (полностью)
  - "plans/EDUFY-2/root/10_design/processes/FSM-09_year-promotion.md" (полностью)
  - "plans/EDUFY-2/root/10_design/processes/FSM-10_education-form-change.md" (полностью)
  - "plans/EDUFY-2/root/10_design/processes/FSM-20_teacher-vetting.md" (полностью)
  - "plans/EDUFY-2/root/10_design/processes/99_PROCESS_COVERAGE.md" (полностью); FSM-01/06/21 — по границам
  - "plans/EDUFY-2/root/10_design/domains/DP-12_transitions-data.md" (полностью, 307 стр.)
  - "docs/03_Dev/Database_Schema (Edufy).md" §0, §1, §2, §3.12, §3.16, §3.17, §4, §5 (74–102 + enforcement), §6, §7, §11, §12
  - "plans/EDUFY-2/root/10_design/19_MODULE_MAP.md" §1, §2, §3, §4, §5
  - "plans/2026.08.06-EDUFY-BUILD/findings/canon-revision-audit.md" (тела F-19/F-20/F-21/F-22/F-23/F-27/F-33/F-36/F-37/F-38/F-40/F-41/F-75/F-77/F-86)
  - "plans/2026.08.06-EDUFY-BUILD/phases/P0.md" (items P0.6, P0.7, P0.11, P0.13), "phases/P1.md" (P1.4, P1.5), "phases/P2.md" (P2.2, P2.5), "phases/P5.md" (P5.1–P5.3), "phases/P3.md"/"P7.md"/"P10.md"/"P13.md" (границы)
  - "docs/03_Dev/Legal_Compliance.md" (полностью, 182 стр.)
---

# P6 — разведка канона волны W5 (координаторы переходов FSM-02/04/05/07/08/09/10 + FSM-20)

> **Жанр.** §A–§I — ДОСЛОВНЫЕ выписки канона с адресом `файл`/`файл:строка`. Где канон
> молчит — так и написано, с точной командой грепа и числом совпадений; отсутствие факта
> — самостоятельный факт, а не пропуск разведки. §J — расхождения канона: обе стороны
> процитированы, вердикт-КАНДИДАТ приложен, но решение принимает проектировщик фазы —
> разведка канон не правит (D5).
> Канон процессов/доменов физически лежит в `plans/EDUFY-2/root/10_design/**` до исполнения
> P0.1 (после синка те же файлы — `docs/03_Dev/design/**`); БД-спека уже в `docs/03_Dev/`.
> Все факты несут `RAG:— (repo-grounded: <файл>)`; юр-нормы цитируются ТАК, КАК их
> формулирует канон, с сохранением его собственных пометок `[UNVERIFIED]`.

**Разобрано FSM-спек: 8** (FSM-02, FSM-04, FSM-05, FSM-07, FSM-08, FSM-09, FSM-10, FSM-20)
+ границы FSM-01/FSM-06/FSM-21 + агрегат `99_PROCESS_COVERAGE.md`.

---

## §A. Паттерн FSM — обязательная форма (00_FSM_PATTERN.md)

`RAG:— (repo-grounded: plans/EDUFY-2/root/10_design/processes/00_FSM_PATTERN.md)`

### A.1 Четыре разнесённых слоя (§1, дословная таблица)

> | Слой | Вопрос | Зависит от | Где в спеке |
> |:--|:--|:--|:--|
> | **Topology** | существует ли ребро `from → to`? | только состояние | таблица рёбер (колонки from→to) + mermaid |
> | **Guard** | применимо ли ребро *в принципе* сейчас? | **только subject** (payload), БЕЗ actor | колонка Guard |
> | **Policy** | может ли *этот актор* запустить ребро? | actor + subject | колонка Policy |
> | **Action** | что происходит при запуске? | subject + payload | колонка Action |

### A.2 Четыре инварианта слоёв (§1, дословно)

> 1. **Guard не знает про актора.** Слова «админ», «родитель», «модератор», «директор» в
>    Guard-колонке запрещены. Guard читает атрибуты subject и связанных с ним сущностей
>    (например, «у автора листинга `status=verified`» — легально: автор — атрибут subject,
>    не инициатор перехода).
> 2. **Policy не дублирует топологию и Guard.** «Процесс не завершён» — это топология (из
>    терминального состояния рёбер нет); «данные заполнены» — Guard. Policy отвечает ровно
>    на «какие роли/акторы вправе».
> 3. **Action — единственное место побочных эффектов.** Создание строк, close+open членств,
>    `ntf_`-уведомления (с указанием category из реестра §3.9 канона), `audit_log` —
>    перечисляются явно. Смена состояния subject НЕ перечисляется (её делает сама машина).
> 4. **Один путь записи.** Любая смена статуса-носителя — через ребро; прямой `UPDATE status`
>    вне машины запрещён (реализационный grep-контракт, фиксируется здесь как инвариант
>    спеки для планов-потомков).

### A.3 Именование рёбер (§2, дословно)

> - Формат: `<process>.<verb>` — slug процесса (англ., один на спеку, объявляется в «Контексте
>   процесса») + глагол/глагольная группа в snake_case: `enrollment.activate`,
>   `transfer.donor_release`, `course.send_to_moderation`.
> - Имя уникально в пределах процесса. Кросс-процессные ссылки (комбинации, edge-cases) —
>   только по именам рёбер (`transfer.complete`), не по парам состояний.
> - Системные/джобовые рёбра именуются так же (`course.start_prescreen`) — «system» это Policy,
>   не особый вид ребра.

### A.4 Композиция машин (§5, дословно)

> - каждая машина — своё state-поле одного subject; своя таблица состояний и рёбер;
> - имена рёбер всех машин — в едином неймспейсе процесса (уникальность сквозная);
> - синхронизация машин — ТОЛЬКО через Action: ребро машины A в Action инициирует ребро
>   машины B по имени (`course.approve` → fire `course.publish`), атомарно в одной транзакции
>   (паттерн инв. 26 канона). Ребро «двигающее обе машины сразу» не существует;
> - иерархические/вложенные FSM не вводятся; новые абстракции сверх четырёх слоёв — запрещены.

### A.5 Прочие несущие правила (§4, §6)

> - Каждое состояние имеет носителя `таблица.поле=значение` либо строку в Delta-candidates.
>   «Где-то в схеме» не принимается (правило P3.5).
> - Судьбы данных при переходах — по матрице DP-12 §2.3 (исчерпывающий канон): сущность вне
>   матрицы по умолчанию НЕ затрагивается; «перенесём заодно» запрещено (инв. 94).
> - **Никаких shortcut-рёбер под UI.** Одномоментное оформление (админ провёл всё за минуту) =
>   последовательный fire штатных рёбер одной сессией UI, а не отдельное ребро-дырка в топологии.
> - **Уведомления:** Action указывает `ntf_`-категорию из реестра
>   (`grades/homework/attendance/behavior/messages/social/billing/ai_summaries/crisis/enrollment/schedule/moderation`);
>   новая категория = Delta-candidate.

### A.6 Связь Action ↔ `ntf_`-категория — единственная норма канона

Канон НЕ вводит отдельной таблицы маршрутизации: категория указывается прямо в Action ребра
(§6 выше). Реестр категорий — `docs/03_Dev/Database_Schema (Edufy).md` §3.9 дословно:

> `user_id → users · category str(30) (grades/homework/attendance/behavior/messages/social/billing/ai_summaries/crisis/enrollment/schedule/moderation) · channel str(10) (inapp/push/email/sms/telegram) · is_enabled bool=true · ts`
> `unique(user_id, category, channel)`
> Категория расширена тремя значениями (DP-08 D-1): `enrollment` (заявка с витрины),
> `schedule` (замена/перенос урока), `moderation` (разрешение жалобы подателю) — PHP-enum, additive.

**Категории, используемые восемью спеками фазы:** `enrollment` (FSM-02/04/07/08/09/10),
`schedule` (FSM-05 — обе машины), `moderation` (FSM-20). Иных категорий фаза не порождает.

---

## §B. Восемь FSM-спек — дословная фактура

### B.1 FSM-02 `transfer` — перевод между школами

`RAG:— (repo-grounded: processes/FSM-02_school-transfer.md)`

**Носитель (§1):** `idt_student_transfers.status` — «координатор процесса; инв. 95: координатор ≠
членство, факты членства несут только enrollment-строки». **Владелец финализации enum
`StudentTransferStatus`.**

**Состояния (§3):** `draft` · `pending_donor` · `pending_recipient` · `approved` ·
`completed` (терминал, + `completed_at`) · `cancelled` (терминал).
`approved` — «обе стороны подтвердили; приёмная школьная строка открыта — переходный период
двойного членства (инв. 75, DP-12 сц.10)».

**9 рёбер (§4), дословно по колонкам:**

| Имя | from → to | Guard (только subject) | Policy | Action (сокращений нет) |
|:--|:--|:--|:--|:--|
| `transfer.initiate` | `[*]` → `draft` | у ученика есть активный эпизод `idt_school_enrollments` в `from_school` (если донор на платформе); `from_school_id` и `to_school_id` не совпадают; нет другой нетерминальной transfer-строки того же ученика с той же парой школ | родитель; админ донора или приёмника | создать `idt_student_transfers(status=draft, initiated_by, reason?, requested_at)`; `from_enrollment_id` = активный эпизод донора |
| `transfer.submit` | `draft` → `pending_donor` | `from_school_id` NOT NULL | инициатор заявки; админ вовлечённой школы | `ntf_` `category=enrollment` админам донора |
| `transfer.submit_external_donor` | `draft` → `pending_recipient` | `from_school_id` IS NULL И `to_school_id` NOT NULL | инициатор; админ приёмника | `ntf_` `category=enrollment` админам приёмника |
| `transfer.donor_release` | `pending_donor` → `pending_recipient` | `to_school_id` NOT NULL; `from_enrollment_id` указывает на строку `is_active=true` | админ/секретарь донора; fallback — платформенный админ (edge-case 6) | зафиксировать согласованную дату выбытия и `exit_order_ref`; `ntf_` `category=enrollment` приёмнику и инициатору |
| `transfer.donor_release_outbound` | `pending_donor` → `approved` | `to_school_id` IS NULL | админ/секретарь донора | как у `donor_release`, без уведомления приёмника |
| `transfer.accept` | `pending_recipient` → `approved` | у ученика НЕТ активного эпизода в `to_school` (инв. 92; параллельные школы не в счёт — скоуп пары) | админ/секретарь приёмника (решение о местах — его компетенция, не Guard) | открыть приёмную строку `idt_school_enrollments(status=active, entry_basis=transfer_in, enrolled_at=согласованная дата)`; записать `to_enrollment_id`; начинается легальное двойное членство донор+приёмник (инв. 75); `ntf_` `category=enrollment` сторонам |
| `transfer.reject` | `pending_recipient` → `cancelled` | — | админ/секретарь приёмника | причина — в audit_log/строке; `ntf_` `category=enrollment` инициатору; новая попытка = новая заявка |
| `transfer.complete` | `approved` → `completed` | если донор на платформе: `from_enrollment_id` задан и строка ещё `is_active=true`; если приёмник на платформе: `to_enrollment_id` задан и строка активна (инв. 95) | админ приёмника; для outbound-ветки — админ донора | см. полный текст ниже |
| `transfer.cancel` | `draft \| pending_donor \| pending_recipient \| approved` → `cancelled` | — | инициатор (родитель); админ вовлечённой школы | если приёмная строка уже открыта — close её шагом отмены (`exit_basis=other`, edge-case 7); `ntf_` `category=enrollment` сторонам |

**Action `transfer.complete` — дословно (самый нагруженный Action всей фазы):**

> close донорских членств: школьная строка (`status=left`, `exit_basis=transfer`, `exit_order_ref`,
> `left_at`), класс-строки (`left_reason=school_transfer`, инв. 9 канона), открытый эпизод отпуска
> `idt_enrollment_leaves` донорской строки, если есть (`ended_at` — перевод из `academic_leave`,
> edge-case 8; требование `FSM-08` §7 №1), ШКОЛЬНЫЕ секции донора `org_club_members` — close шагом
> процесса, внешкольные не трогаются (DP-11 сц.8, инв. 85); пост-шаги матрицы судеб DP-12 §2.3
> (digest-строка контекста B — сервисный триггер; soc-членства донора close); всё остальное матрицы —
> бездействие по правилу (инв. 94); `completed_at`; `ntf_` `category=enrollment` сторонам

**Финализация enum (§6, дословно):**

> провизорный набор `draft, pending_donor, pending_recipient, approved, completed, cancelled`
> **подтверждён без изменений — 6 значений, финал**. Решения, закреплённые топологией:
> (а) подтверждения СТРОГО последовательны — донор, затем приёмник …; (б) отдельного статуса
> «отказано» нет — отказ приёмника терминален в `cancelled`, различение «кто прервал» — по имени
> ребра в audit_log (`transfer.reject` vs `transfer.cancel`), не по значению enum (анти-дубль семантики).

**Delta-candidates FSM-02 (§7) — УЖЕ ПРИМЕНЕНЫ в §3.16 схемы:** №1 `+agreed_exit_date date?` и
`+exit_order_ref str(100)?`; №2 `+resolution_note str(200)?`.

**AC (§8):** AC-1 happy-path обе школы · AC-2 отказ Policy (`accept` пытается админ донора) ·
AC-3 отказ Guard (`complete` при пустом `to_enrollment_id` → «инв. 95 — completed без открытой
приёмной строки невозможен», донорские членства НЕ закрыты) · AC-4 multi-school (членство B не
изменилось ни одним полем) · AC-5 отказ приёмника.

**Юр-пометка канона (edge-case 6, дословно):** «Юридически донор не имеет права вето на перевод по
заявлению родителя (юр-грань 273-ФЗ — `[UNVERIFIED]`, адресат: юр-пакет волны)». `[UNVERIFIED]`
поставлен САМИМ каноном.

### B.2 FSM-04 `expulsion` — отчисление/выбытие

`RAG:— (repo-grounded: processes/FSM-04_student-expulsion.md)`

**Носитель (§1, дословно):** «субъект — строка `idt_school_enrollments` самого ученика в школе;
процессные фазы ДО закрытия (заявление/рассмотрение/решение) носителя в схеме не имеют →
Delta-candidate №1 … Финальное состояние — та же строка, `status=left`».

**Состояния (§3):** `active` (`status ∈ {active, academic_leave}`) · `requested` · `in_review` ·
`approved` (все три — «носителя нет → Delta-candidate №1») · `expelled` (терминал,
`status=left` + `exit_basis`, `exit_order_ref`, `left_at`) · `cancelled` (терминал, носителя нет).

**5 рёбер (§4):** `expulsion.request` · `expulsion.take_in_review` · `expulsion.approve` ·
`expulsion.finalize` · `expulsion.cancel`.

Дословно ключевые Guard/Action:

> `expulsion.request` | `active` → `requested` | Guard: активная строка
> `idt_school_enrollments(status ∈ {active, academic_leave})` существует для этой школы; НЕТ
> нетерминальной строки `idt_student_transfers`, ссылающейся на эту строку как `from_enrollment_id`
> (комбинация с переводом — edge-case 7) | Policy: родитель (заявление); школьный админ/секретарь |
> Action: создать Delta-candidate №1 (кейс-запись: `initiator`, `basis_hint ∈ {parent_decision,
> school_decision, graduation}`, `reason?`); `ntf_` `category=enrollment` …

> `expulsion.finalize` | `approved` → `expelled` | Guard: школьная строка ещё `is_active=true`; НЕТ
> нетерминальной строки `idt_student_transfers`, ссылающейся на неё как `from_enrollment_id` | Policy:
> школьный админ/секретарь | Action: close `idt_school_enrollments` (`status=left`, `exit_basis`,
> `exit_order_ref`, `left_at`); close класс-строку (`left_reason` — `graduation` для выпуска
> [Delta-candidate №2] либо `withdrawal` для остальных ветвей, инв. 9); если эпизод был
> `academic_leave` — закрыть открытый `idt_enrollment_leaves` (`ended_at`); ШКОЛЬНЫЕ секции
> `org_club_members` — close шагом процесса, внешкольные не трогаются (DP-11 сц.8); `ntf_`
> `category=enrollment` родителю

**Детерминация `exit_basis` (§4, дословно):**

> Выбор итогового `exit_basis` — Guard-независимая детерминация в Action `approve`, по `basis_hint`
> заявки: `parent_decision` (заявление родителя без названного приёмника), `school_decision`
> (решение школы — Delta-candidate №3 …), `graduation` (выпускной класс), `family_education`
> (переход на семейную форму без выбытия из школьного контингента — граница: если форма меняется
> БЕЗ закрытия строки, это не `expulsion`, а `education_form` UPDATE, DP-12 сц.5/11 …), `unknown`
> (адрес выбытия неизвестен …). `transfer` этим процессом НЕ ставится никогда — это `FSM-02`.

**Юр-пометка канона (§1, дословно):** «Юр-грань дисциплинарного отчисления (273-ФЗ ст. 61: возраст
15+, согласование комиссии по урегулированию споров, органа опеки, органа местного самоуправления) —
`[UNVERIFIED]`, адресат юр-пакет волны … структурно эта FSM её не блокирует».
Edge-case 4: «Guard `finalize` проверяет только целостность членства, не юридическую полноту решения».

**Delta-candidates (§7):** №1 координатор процесса (применён — `idt_student_expulsions`, §3.17);
№2 `left_reason` +`graduation` (применён, §4 каталога); №3 `exit_basis` +`school_decision`
(применён, §3.16 и §4 каталога).

**AC (§8):** AC-1 happy-path заявление родителя · AC-2 happy-path выпуск · AC-3 multi-school ·
AC-4 отказ Guard (комбинация с переводом) · AC-5 отказ Policy (админ школы B).

### B.3 FSM-05 `class_transfer` — перевод внутри школы (ДВЕ машины)

`RAG:— (repo-grounded: processes/FSM-05_intra-school-transfer.md)`

**Slug (§1, дословно):** «`class_transfer` (не `transfer` — во избежание коллизии с кросс-школьным
FSM-02)».

**Носители (§1):**
> - Машина «класс»: `idt_student_enrollments` (класс-зерно, close+open, инв. 9);
> - Машина «подгруппа»: `org_class_group_members` (простая таблица присутствия, БЕЗ статусной
>   колонки — смена группы = DELETE старой строки + INSERT новой в одной транзакции).

**Состояния машины «класс» (§3.1):** `enrolled` · `requested` (носителя нет → DC №1) · `approved`
(носителя нет → DC №1) · `reassigned` (**терминал**: новая класс-строка активна; старая закрыта
`left_reason=class_transfer`) · `cancelled` (**терминал**, носителя нет → DC №1).

**Состояния машины «подгруппа» (§3.2):** `unassigned` · `assigned`; «Машина «подгруппа» не имеет
терминала в классическом смысле … она живёт весь период членства ученика в классе».

**7 рёбер (§4), единый неймспейс `class_transfer.*`:**

| Имя | from → to | Guard | Policy | Action |
|:--|:--|:--|:--|:--|
| `class_transfer.request` | `enrolled` → `requested` | активная класс-строка существует; целевой класс `org_classes` той же школы (`school_id` совпадает), `is_active=true` | родитель; школьный админ/секретарь | создать DC №1 (`initiator`, `target_class_id`, `reason?`); `ntf_` `category=schedule` |
| `class_transfer.approve` | `requested` → `approved` | целевой класс всё ещё `is_active=true`, того же `academic_year_id`, что текущий | школьный админ/секретарь | зафиксировать `target_class_id`, `reason`; `ntf_` `category=schedule` родителю |
| `class_transfer.execute` | `approved` → `reassigned` | старая класс-строка ещё `is_active=true` | школьный админ/секретарь | close старую класс-строку (`left_reason=class_transfer`, инв. 9); open новую (`class_id=target`, `enrolled_at=today`); Action инициирует `class_transfer.unassign_group` для всех активных подгрупп старого класса по имени (§5 паттерна — атомарно); `ntf_` `category=schedule` |
| `class_transfer.cancel` | `requested \| approved` → `cancelled` | — | инициатор; школьный админ | `ntf_` `category=schedule` |
| `class_transfer.assign_group` | `unassigned` → `assigned` | целевая группа `org_class_groups.is_active=true`, `group.class_id` = текущий класс ученика; НЕТ активной строки того же `kind` для этого ученика в этом классе (дизъюнктность, DP-02 §5.2 — правило приложения, enforced здесь Guard'ом) | учитель-предметник группы; школьный админ | INSERT `org_class_group_members(group_id, student_id)`; `ntf_` `category=schedule` |
| `class_transfer.reassign_group` | `assigned` → `assigned` | целевая группа `.is_active=true`, того же `class_id` и `kind`, что текущая | учитель-предметник (донор ИЛИ приёмник); школьный админ | атомарно DELETE старой строки + INSERT новой; `ntf_` `category=schedule` |
| `class_transfer.unassign_group` | `assigned` → `unassigned` | — | школьный админ; учитель-предметник; системно (Action `execute`) | DELETE строки; `ntf_` не рассылается при системном вызове |

**Дизъюнктность (§6, дословно):** «Дизъюнктность подгрупп (1 группа на `kind` в классе) | правило
приложения (DP-02 §5.2), enforced Guard'ом этой FSM, **НЕ DB-constraint**».

**Категория уведомлений (§6, дословно):** «`ntf_preferences.category=schedule` (расписание/состав
класса — не членство в школе, отличие от FSM-01/02/04)».

**Delta-candidates (§7):** №1 координатор (применён — `org_class_transfers`, §3.17); №2 история
подгрупп — «на вырост, deletion-test не пройден однозначно», **ОТКЛОНЁН** решением P6.2
транскрипции (§3.17 дословно: «**Отклонённый кандидат** (P6.2 решение при транскрипции, YAGNI)»).

### B.4 FSM-07 `relocation` — смена города (router, НЕ машина)

`RAG:— (repo-grounded: processes/FSM-07_city-relocation.md)`

**Форма (§1, дословно):** «**Форма процесса — МАРШРУТИЗАЦИЯ, не новая машина состояний.** Вердикт
фундамента (DP-12 §2 сц.9, дословно): «город/регион — НЕ факт ученика в модели
(`idt_student_profiles.region_id` — легаси-денорм, инв. 76); регион производен от школы
(`org_schools → org_regions`). Переезд материализуется ЛИБО как перевод в школу другого города
(= FSM-02 без изменений), ЛИБО как ничего …, ЛИБО — та же школа дистанционно — как смена
`education_form` (FSM-10). «Смена города» — не самостоятельная структура»».

**Единственное ребро (§4):**

> `relocation.classify` | `[*]` → `resolved_via_transfer \| resolved_via_remote_form \|
> resolved_via_no_action` | Guard: у ученика есть активная строка `idt_school_enrollments`
> (`status ∈ {active, academic_leave}`) в вовлечённой школе | Policy: админ вовлечённой школы (по
> обращению семьи) | Action: зафиксировать факт и выбранный маршрут в `audit_log`
> (`category=enrollment`); при маршруте «перевод» — инициатор ДАЛЬШЕ исполняет `transfer.initiate`
> (FSM-02) отдельным шагом; при маршруте «дистант» — `form.change` (FSM-10) отдельным шагом; при
> «без действий» — иных шагов нет

**Delta-candidates (§7):** «— | Намеренно НЕ предлагается «состояние заявлено о переезде» /
отдельная intake-сущность: DP-12 §3 явным deletion-test отклонил структуры смены города …».

**Носитель факта (§6):** «`audit_log` (запись `relocation.classify`, `category=enrollment`)» —
единственный носитель; собственных таблиц процесс не имеет.

### B.5 FSM-08 `leave` — академический отпуск (ДВЕ машины)

`RAG:— (repo-grounded: processes/FSM-08_academic-leave.md)`

**Носители (§1):** машина A — `idt_school_enrollments.status` (`active ↔ academic_leave`);
машина B — `idt_enrollment_leaves` (эпизоды отпуска, append-only).

**5 рёбер (§4), дословно:**

| Имя | from → to | Guard | Policy | Action |
|:--|:--|:--|:--|:--|
| `leave.grant` | (A) `active` → `academic_leave` | НЕТ уже открытого эпизода (`idt_enrollment_leaves` без `ended_at`) на этом членстве | школьный админ/секретарь (по заявлению родителя) | закрыть активные класс-строки школы (`left_reason=academic_leave`, инв. 93); файр машины B `leave.open_episode` этой же транзакцией; `ntf_` `category=enrollment` родителю |
| `leave.open_episode` | (B) `[*]` → `open` | — (инициируется только Action `leave.grant`, не напрямую) | школьный админ/секретарь (тот же вызов) | создать `idt_enrollment_leaves(starts_at, planned_until?, reason?, created_by)` |
| `leave.extend` | (B) `open` → `open` | эпизод ещё не закрыт (`ended_at IS NULL`) | школьный админ/секретарь | `UPDATE planned_until` текущего эпизода + `audit_log` (история продления — в audit_log, не новая строка, TR-3) |
| `leave.return` | (A) `academic_leave` → `active` | для очной формы — класс приёма при возврате определён | школьный админ/секретарь | файр машины B `leave.close_episode` этой же транзакцией; **открыть НОВУЮ класс-строку (инв. 9 — класс мог смениться)**; `ntf_` `category=enrollment` родителю |
| `leave.close_episode` | (B) `open` → `closed` | — (инициируется только Action `leave.return`, UI-входа нет) | школьный админ/секретарь | закрыть эпизод: `ended_at` (`ended_at < planned_until` = досрочный, `= planned_until` = штатный — различие не топологическое, только по дате) |

**Второй отпуск (§4, дословно):** «после `leave.return` (`active`, эпизод `closed`) повторный
`leave.grant` создаёт НОВУЮ строку `idt_enrollment_leaves` (append-only, TR-3), история первого
эпизода не затирается».

**Бессрочный отпуск (edge-case 7):** «`planned_until` не задан при `grant` — легально (`planned_until
date?`, nullable); `leave.return` исполняется по фактическому обращению».

**Delta-candidate №1 (§7):** процессное требование к Action FSM-02/FSM-04 — «**Статус: выполнено** …
Действий P6 не требует — остаётся записью-трассой».

**Фикс аудита P3 (§10 отметка 2, дословно):** «`leave.return` разведён по §5 канона (только машина A;
переход `open→closed` машины B покрывает ровно одно ребро `leave.close_episode`, файрится по имени
из Action `leave.return`) — было ложное ✅ при дубле перехода».

### B.6 FSM-09 `promotion` — годовой переход

`RAG:— (repo-grounded: processes/FSM-09_year-promotion.md)`

**Форма (§1, дословно):** «тонкая ДЕКЛАРАЦИЯ решения поверх УЖЕ существующего as-is механизма летнего
rollover … FSM-09 не вводит новый носитель и не заменяет массовый job — она формализует per-student
РЕШЕНИЕ … потому что «один путь записи» (§1 инв. 4) требует: ЛЮБАЯ смена статуса-носителя — через
ребро, включая массовые операции (batch = то же ребро, исполненное N раз)».

**Состояния (§3):** `enrolled_current_year` (входная точка) · `promoted` (терминал) · `retained`
(терминал) · `graduated` (терминал).
`retained` дословно: «второй год в том же классе — retention ВЫВОДИМ сравнением grade двух смежных
строк (DP-12 сц.6: «поле не заводится, деривация»), `left_reason` идентичен `promoted`».

**3 ребра (§4):**

| Имя | from → to | Guard | Policy | Action |
|:--|:--|:--|:--|:--|
| `promotion.promote` | → `promoted` | (а) текущая класс-строка активна; (б) `org_classes.grade` текущего класса НЕ последний класс школы (для последнего — только `graduate`, не `promote`) | классный руководитель/школьный админ; либо batch-job (Policy = системная роль) | close текущую класс-строку (`left_reason=year_end`); open НОВУЮ класс-строку следующего года, `grade+1` (комплектование конкретного `class_id` — административный шаг школы, вне Guard); школьная строка НЕ трогается (TR-6); `ntf_` `category=enrollment` |
| `promotion.retain` | → `retained` | текущая класс-строка активна | классный руководитель + утверждение директора (педсовет — вне FSM, фиксируется `comment`/audit_log) | close текущую класс-строку (`left_reason=year_end` — ТОТ ЖЕ, что у `promote`); open НОВУЮ класс-строку, `grade` БЕЗ инкремента, новый `academic_year_id`; `ntf_` |
| `promotion.graduate` | → `graduated` | текущий класс — последний класс школы (`org_classes.grade` = максимальный уровень школы) | классный руководитель/школьный админ; утверждение приказом — вне FSM | close класс-строку (`left_reason=year_end`); close школьную строку (`status=left`, `exit_basis=graduation`, `left_at`); школьные секции — close шагом процесса; `ntf_` `category=enrollment` |

**Ключевое замечание §4 (дословно):** «Выбор ребра per student … — решение школы, не
Guard-детерминация; Guard'ы лишь ОТСЕКАЮТ невозможные комбинации (retain на последнем классе легален —
второгодник выпускного класса это retain, не graduate; graduate на не-последнем классе — Guard
отклоняет)».

**Alumni (edge-case 5, дословно):** «отдельной alumni-роли/сущности платформа НЕ заводит —
различимость «выпускник vs прочее выбытие» дана самим `exit_basis=graduation` среди `left`-строк …
Alumni-портал/остаточный доступ — продуктовая функция вне scope волны (Delta-candidate №1)».

**AC (§8):** 6 AC, включая AC-3 «отказ Guard — graduate не на последнем классе» (школа с
максимальным уровнем 11, попытка graduate из 9-го).

### B.7 FSM-10 `form` — смена формы обучения + аттестационный цикл (ДВЕ машины)

`RAG:— (repo-grounded: processes/FSM-10_education-form-change.md)`

**Граница с FSM-04 (§1, дословно):** «если семья уходит на семейное обучение и ПОКИДАЕТ платформенную
школу вовсе (`status=left`, `exit_basis=family_education`) — это `FSM-04`, не этот процесс. Этот FSM
владеет ТОЛЬКО сценарием, где ученик ОСТАЁТСЯ формально зачислен в школе (для периодической
аттестации через НЕЁ), меняя `education_form` на школьной строке без её закрытия».

**Носители (§1):** машина A — `idt_school_enrollments.education_form`; машина B —
`idt_student_enrollments` (класс-зерно) — «короткие аттестационные строки, `left_reason=attestation_end`».

**5 рёбер (§4):**

| Имя | from → to | Guard | Policy | Action |
|:--|:--|:--|:--|:--|
| `form.change` | (A) `full_time \| part_time \| distance` → любая из этих трёх (не текущая) | — | школьный админ/секретарь | `UPDATE education_form` + `audit_log` (**без history-таблицы** — DP-12 сц.11); класс-строка НЕ закрывается; `ntf_` `category=enrollment` |
| `form.switch_to_alternative` | (A) `full_time \| part_time \| distance \| family \| self_education` → `family \| self_education` (не текущая) | если ИЗ `full_time/part_time/distance` — активная класс-строка существует | школьный админ/секретарь | `UPDATE education_form`; если источник — очная/заочная/дистант: close текущую класс-строку (носитель причины — Delta-candidate №1); файр машины B `form.attestation_open` этой же транзакцией; `ntf_` |
| `form.return_to_regular` | (A) `family \| self_education` → `full_time` | назначен класс приёма | школьный админ/секретарь | `UPDATE education_form=full_time`; open НОВУЮ класс-строку (инв. 9); файр `form.attestation_close` (если есть открытый эпизод); `ntf_` |
| `form.attestation_open` | (B) `[*]` → `attestation_active` | форма школьной строки ∈ `{family, self_education}` (Guard читает связанную школьную строку — легально: атрибут subject, не актора) | школьный админ/секретарь | создать `idt_student_enrollments(is_active=true)` на период аттестации |
| `form.attestation_close` | (B) `attestation_active` → `attestation_closed` | — | школьный админ/секретарь | close строку (`left_reason=attestation_end`); **исход (сдана/не сдана) — читается из `jrn_marks` периода, отдельного поля FSM не заводит** |

**Финализация `EducationForm` (§6, дословно):** «провизорный набор `full_time, part_time, distance,
family, self_education` — **процессно достаточен, 5 значений, без изменений**; топология не требует
шестого значения … **юр-детализация терминов — вне волны, DP-12 §6.1**».

**Delta-candidate №1 (§7):** `ClassEnrollmentLeftReason` +`form_change` — **применён** (§4 каталога).

**Edge-case 5 (дословно):** «`form.return_to_regular` файрит `form.attestation_close` НЕЗАВИСИМО от
того, сдана аттестация или нет … отдельного guard-условия «аттестация обязана быть завершена перед
возвратом» НЕ вводится — семья вправе вернуться к очной форме в любой момент (юр-грань — вне схемы)».

### B.8 FSM-20 `vetting` — верификация/допуск учителя

`RAG:— (repo-grounded: processes/FSM-20_teacher-vetting.md)`

**Развилка «платформенная vs пошкольная» — РЕШЕНА (§1, дословно):**

> **Решение: пошкольный допуск.** Верификация — атрибут школьного членства
> (`idt_staff_verifications`, 1:1 с конкретной парой `user_id/school_id` через `school_staff_id`),
> не платформенный профиль. Платформенная сертификация как самостоятельная сущность НЕ вводится —
> противоречила бы D5 (школа — субъект решения о своём составе, N:N — не иерархия с платформой на
> вершине). Повторная проверка при добавлении второй школы смягчена fast-track-веткой, а не
> устранена: институциональное решение школы остаётся ОБЯЗАТЕЛЬНЫМ каждый раз (RAG:✅ P1.4).

**Носитель (§1, дословно):** «`idt_staff_verifications.status` (Delta-candidate — §7 №1; **таблицы в
схеме сегодня нет**, машина проектируется «на вырост», решает P6)». (На момент разведки таблица УЖЕ
транскрибирована в §3.17 БД-спеки — см. §D.2.)

**8 состояний (§3.1):** `submitted` · `prescreen` · `prescreen_hold` · `in_review` ·
`changes_requested` · `approved` (терминал) · `rejected` (терминал) · `withdrawn` (терминал).

**13 рёбер (§4) — ключевые Guard/Action дословно:**

| Имя | from → to | Guard | Policy | Action |
|:--|:--|:--|:--|:--|
| `vetting.submit` | `[*]` → `submitted` | нет нетерминальной `idt_staff_verifications` по `school_staff_id` (частичный unique — §7 №1); заявитель заполнил обязательные поля анкеты (состав — юр-пакет) | заявитель | upsert `idt_school_staff(is_active=false)`; создать `idt_staff_verifications(status=submitted)`; `ntf_` `category=moderation` школьному проверяющему |
| `vetting.start_prescreen` | `submitted` → `prescreen` | — | система | синхронный вызов `PrescreenRequest` (`content.kind=profile_field`, `media[]`=сканы документов, `actor.age_band=adult`) |
| `vetting.prescreen_allow` | `prescreen` → `in_review` | `PrescreenResponse.verdict=allow` | система | если `content_out` присутствует — заменить текст анкеты очищенным; очередь проверяющего, приоритет normal; `ntf_` `category=moderation` |
| `vetting.prescreen_hold` | `prescreen` → `prescreen_hold` | `PrescreenResponse.verdict=hold` | система | сохранить `case_id` (обязателен по схеме при `hold`) |
| `vetting.prescreen_reject` | `prescreen` → `changes_requested` | `PrescreenResponse.verdict=reject` (синхронный) | система | `review_notes` из `reasons[]`; `ntf_` заявителю — **материалы отклонены пре-скрином, НЕ заявка целиком** (безопасный дефолт: AI не выносит окончательный вердикт о человеке) |
| `vetting.prescreen_resolved_allow` | `prescreen_hold` → `in_review` | получен `ModerationResolution(case_id, verdict=allow)` | система (вебхук) | очередь проверяющего, приоритет elevated; `ntf_` |
| `vetting.prescreen_resolved_reject` | `prescreen_hold` → `changes_requested` | `ModerationResolution(case_id, verdict=reject)` | система (вебхук) | `review_notes` из `reasons[]`; `ntf_` |
| `vetting.request_changes` | `in_review` → `changes_requested` | — | школьный/платформенный проверяющий | `review_notes`; `ntf_` |
| `vetting.resubmit` | `changes_requested` → `submitted` | — | заявитель | `ntf_` проверяющему |
| `vetting.approve` | `in_review` → `approved` | — | школьный проверяющий (институциональное решение школы) | `reviewed_by`, `resolved_at`; **атомарно `idt_school_staff.is_active=true`**; `ntf_` `category=moderation` заявителю+школе |
| `vetting.reject` | `in_review` → `rejected` | — | школьный проверяющий | `reviewed_by`, `review_notes`, `resolved_at`; `idt_school_staff` остаётся `is_active=false` (запись — исторический факт отказа, не удаляется); `ntf_` |
| `vetting.withdraw` | `submitted \| prescreen \| prescreen_hold \| in_review \| changes_requested` → `withdrawn` | — | заявитель | `resolved_at`; `idt_school_staff` остаётся `is_active=false` |
| `vetting.fast_track_from_existing` | `[*]` → `in_review` | у заявителя ЕСТЬ ≥1 `idt_staff_verifications(status=approved)` на ДРУГОЙ школе; **НЕТ активной санкции `mod_sanctions(kind IN (teaching_suspension, platform_ban), status=active)`** у заявителя (кросс-стык FSM-21) | заявитель | создать `idt_staff_verifications(status=in_review, reused_from_verification_id=<исходная approved-запись>)`, минуя `submitted`/`prescreen`; `ntf_` `category=moderation` школьному проверяющему НОВОЙ школы — институциональное решение школы всё равно обязательно |

**Маппинг вердиктов контракта (§6, исчерпывающий, 5 строк):** `PrescreenResponse.verdict=allow/hold/
reject` → `vetting.prescreen_allow/hold/reject`; `ModerationResolution.verdict=allow/reject` →
`vetting.prescreen_resolved_allow/reject`. Дословно: «Дыр в контракте `sockit.moderation.prescreen`
v1.1 НЕ найдено … все 5 значений двух enum'ов контракта имеют маппинг-строку, эскалация не требуется».

**Edge-case 2 (таймаут hold, дословно):** «контракт не определяет таймаут резолюции … Разбор до корня:
носителя таймаут-политики нет → Delta-candidate №2 (`ai.vetting_prescreen_hold_timeout_minutes`),
безопасный дефолт — истечение переводит в `in_review` с флагом «пре-скрин не завершён» (fail-closed …),
не в `approved` автоматически».

**Edge-case 4 (дословно):** «Увольнение/уход учителя вне этой FSM — административное закрытие
`idt_school_staff` (`is_active=false` HR-действием школы, не через `vetting`-рёбра) — вне scope этой
FSM; `idt_staff_verifications` остаётся историческим фактом».

**Edge-case 5 (дословно):** «`rejected`-запись школы A не создаёт кросс-школьного запрета по умолчанию
(школьная автономия, нет глобального «чёрного списка» в этой волне — RAG:✅ P1.4: публичные реестры
регуляторов вне scope Edufy)».

### B.9 Матрица покрытия `99_PROCESS_COVERAGE.md` §1 — строки фазы (дословно)

| # | Процесс | Состояний | Рёбер | Delta-candidates | AC | Вердикт |
|:-:|:--|:-:|:-:|:-:|:-:|:--|
| 2 | Перевод между школами (FSM-02) | 6 | 9 | 2 | 5 | покрыт (дыра-схемы → Delta-candidate) |
| 4 | Отчисление ученика (FSM-04) | 6 | 5 | 3 | 5 | покрыт (дыра-схемы → Delta-candidate) |
| 5 | Внутришкольный перевод (FSM-05) | 7 | 7 | 2 | 5 | покрыт (дыра-схемы → Delta-candidate) |
| 7 | Переезд/смена города (FSM-07) | 4 | 1 (router) | — | 5 | покрыт |
| 8 | Академический отпуск (FSM-08) | 4 | 5 | 1 (выполнено) | 5 | покрыт |
| 9 | Годовой переход (FSM-09) | 4 | 3 | 1 (вне волны) | 6 | покрыт |
| 10 | Смена формы обучения (FSM-10) | 7 | 5 | 1 | 7 | покрыт (дыра-схемы → Delta-candidate) |
| 11 | Верификация/допуск учителя (FSM-20) | 8 | 13 | 2 | 5 | покрыт (дыра-схемы → Delta-candidate) |

**Сумма по фазе:** 46 состояний, 48 рёбер, 43 AC (из 85/93/64 всей волны P3).

**Границы (чужие фазы):** FSM-01 `enrollment` — фаза P2 (item P2.5, только ребро
`enrollment.activate`; фазы заявки — P10, D27); FSM-06 `club` — фаза P7; FSM-21 `sanctions` —
фаза P10; FSM-03 `course` — фаза P13.

---

## §C. DP-12 — доменный проход по данным переходов (дословно)

`RAG:— (repo-grounded: plans/EDUFY-2/root/10_design/domains/DP-12_transitions-data.md)`

### C.1 Несущий вердикт §0

> **Вердикт:** вводится школьное зерно — новая таблица `idt_school_enrollments` (D-1); класс-зерно
> `idt_student_enrollments` НЕ переписывается (additive-only: одна nullable-колонка `left_reason`,
> D-4); инв. 9 (close+open) и вся история `jrn_*` неприкосновенны. Event-sourcing НЕ вводится:
> история статусов — строки close+open по канону инв. 9 + append-only эпизоды отпусков (D-3).

### C.2 Что канон ЯВНО не постулирует (§3, дословно) — deletion-test

> Что явно НЕ постулируется (deletion-test): **таблица «приказов» как сущность** (сц.2 —
> `*_order_ref` достаточно); флаг «непрерывный enrollment» (сц.8 — выводится); поле «повторный год»
> (сц.6 — выводится по grade); структуры смены города (сц.9 — частный случай перевода); event-log
> переходов (история = строки двух зёрен + D-2/D-3 + audit_log, event-sourcing не вводится).

**Это прямо противоречит директиве P0.7 «реестр приказов» — см. §J-2.**

### C.3 Шесть провизорных инвариантов TR-1..TR-6 (§4.1, дословно)

- **TR-1 (двухзерновая модель членства).** Активная строка `idt_student_enrollments` (класс) школы X
  требует активной строки `idt_school_enrollments` той же школы со `status=active` — класс-членство ⊂
  школьное членство; проверка — сервис зачисления до INSERT. School-зерновые факты (статус контингента,
  форма обучения, основания, отпуска) живут ТОЛЬКО на школьной строке, класс-зерно их не дублирует.
- **TR-2 (эпизод — close+open, канон инв. 9).** Завершение школьного членства — close строки
  (`status=left`, `left_at`, `exit_basis`, `is_active=false`); повторное зачисление — НОВАЯ строка
  (`entry_basis=re_enrollment`), реанимация закрытой запрещена. Не более одной строки со
  `status ∈ {active, academic_leave}` per `(student_id, school_id)` одномоментно — сервис до INSERT
  (**DB-unique не ставится — запретил бы re-enrollment**); активные строки в РАЗНЫХ школах не
  ограничены (инв. 74/75).
- **TR-3 (академразрыв — состояние, не выход).** Переход `active → academic_leave` НЕ закрывает
  школьную строку (контингент сохраняется), но ОБЯЗАН закрыть активные класс-строки этой школы
  (`left_reason=academic_leave`) — ученик в отпуске не состоит в ростере и не копит пропуски;
  возврат: `status → active` + НОВАЯ класс-строка (инв. 9 — класс мог смениться). Эпизоды отпуска —
  append-only D-3: продление правит `planned_until` текущего эпизода (audit_log), новый отпуск = новая
  строка.
- **TR-4 (перевод управляет только будущим — проекция инв. 55).** Никакие school-scoped данные
  школы-донора (`jrn_*`, `msg_`/`soc_`-история, `idt_consents`, секции, `ai_`-история) при переводе не
  переезжают, не правятся и не отзываются автокаскадом; person-level данные не требуют переноса по
  конструкции (инв. 76/77). Матрица §2.3 — исчерпывающий канон судеб: сущность вне матрицы по
  умолчанию НЕ затрагивается.
- **TR-5 (координатор ≠ членство).** `idt_student_transfers` не порождает и не отменяет членств —
  факты членства несут только enrollment-строки; переход transfer-строки в `completed` обязан ссылаться
  на закрытую донорскую (`from_enrollment_id`, если донор на платформе) и открытую приёмную
  (`to_enrollment_id`, если приёмник на платформе) школьные строки. Двойное активное членство
  донор+приёмник до `completed` — легальное переходное состояние (сц.10).
- **TR-6 (непрерывность — вывод, не флаг).** Школьная строка переживает учебные года: летний rollover
  классов закрывает только класс-строки (`left_reason=year_end`) и НЕ трогает
  `idt_school_enrollments`; continuous vs interrupted enrollment для отчётности выводится из смежности
  школьных строк и `entry_basis` — отдельного поля не существует.

### C.4 Матрица «сущность × судьба при кросс-школьном переводе A→B» (§2.3) — ИСЧЕРПЫВАЮЩИЙ канон

| Сущность | Судьба при переводе | Основание |
|:--|:--|:--|
| `idt_school_enrollments` (D-1) | Строка A: close (`status=left`, `exit_basis=transfer`, связь через D-2); строка B: open (`entry_basis=transfer_in`). Перекрытие активных строк допустимо (сц.10) | TR-2/TR-5; инв. 75 |
| `idt_student_enrollments` (класс) | Строка класса A: close (`left_reason=school_transfer`); строка класса B: open | инв. 9; D-4 |
| `org_club_members` (секции, DP-11) | Школьные секции школы A: close ШАГОМ ПРОЦЕССА (не автокаскадом — FK-связи с enrollments нет); внешкольные (`school_id NULL`): не затрагиваются вовсе | DP-11 сц.8 + инв. 80; принцип инв. 55 |
| `idt_consents` school-scoped (D-A) | НЕ переезжают и НЕ отзываются: строки школы A остаются историей (append-only, инв. 10); школа B собирает СВОИ согласия с нуля | DP-09 сц.2; инв. 55 |
| `idt_student_profiles` / `idt_knowledge_map` | Ничего не делается: person-level … | инв. 76/77 |
| `jrn_*` (marks, attendance, sessions, submissions) | История школы A неприкосновенна — не переезжает, не правится, не пересчитывается; term/year за период с переводом считается по ВСЕМ активным зачислениям периода | инв. 9/19/23–24 |
| `msg_`-членства | Беседы школы A остаются историей (участник не выпиливается); новые беседы — по членству школы B | DP-08 §2.3 |
| `soc_`-членства | Членство class/school-community школы A закрывается, НЕ удаляется; автосоздание членств школы B — её онбординг-механизм | инв. 35; DP-09 сц.10 |
| `jrn_parent_digest` | Строка (parent, student, school=A) перестаёт обновляться (остаётся); строка контекста B создаётся сервисным триггером | инв. 79 |
| B2C-контур (`tut_`/подписка/кредиты B2C) | Не затрагивается | DP-09 сц.8; инв. 78 |
| `bil_` школ | Не затрагиваются: держатель — школа, к ученику счета не привязаны | DP-08 §2.3; инв. 2 |
| `ai_sessions` / `ai_tasks` школы A | История school-scoped остаётся школе A; новые задачи атрибутируются контексту B | инв. 74/78 |
| `ntf_preferences` | Не затрагиваются (user-level, school-скоупа нет — зафиксированное ограничение) | DP-08 С-14; DP-09 §5.2 |
| `gov_`-витрины (DP-10) | Движение попадает в снапшоты обеих школ своих периодов (выбытие у A, приём у B) — источником счётчиков становится D-1 | DP-10 D-3/D-4; инв. 82 |
| `audit_log` | Фиксирует операции перевода; сам не затрагивается ничем | платформенный прецедент §0.3 |

Общий принцип (§2.3, дословно): «перевод управляет только БУДУЩИМ — единственные активные действия
процесса: close членств донора + open членств приёмника; всё остальное в матрице — «бездействие по
правилу», и оно нормативно (молчаливое «перенесём заодно» запрещено)».

### C.5 Настройки `set_` для переходов (§4.2, дословно)

> **Новых ключей нет (счётчик: 0).** Развилки прохода — процессные, не школьно-конфигурационные,
> отклонены явно: (а) состав и порядок approval-цепочки перевода — рёбра/роли FSM (владелец P3), не
> bool-настройка; (б) видимость данных ученика приёмнику до завершения перевода — политика
> приватности (владелец P4/P3, §5.2); (в) закрытие класс-строк при академразрыве — не выбор школы, а
> платформенный канон целостности ростера/посещаемости (TR-3): конфигурируемость здесь порождала бы
> школы, где отпускник копит «н» в журнале.

### C.6 Открытые вопросы DP-12 §6 (дословно, сокращённо)

1. **Юр-грань форм обучения и аттестации экстернов** (сц.5, №8/№14): «провизорные значения
   `EducationForm` и механика «числится только для аттестации» нуждаются в сверке с 273-ФЗ (семейное
   образование / самообразование / экстерн — точные термины и обязанности школы) `[UNVERIFIED]` —
   внешний юр-факт, RAG-сверка не проводилась в этом проходе. Адресат: юр-пакет волны … структуру не
   блокирует (значения enum — additive)».
2. **Видимость данных ученика школе-приёмнику до завершения перевода** (сц.12): «что видит приёмник на
   стадии заявки (ФИО? класс? журнал — очевидно нет) — политика межшкольной приватности … Адресат:
   P3 (guard'ы FSM №1) + P4 (политики контуров)».
3. **Гос-уведомления о движении контингента**: «построчный экспортный контракт — `[UNVERIFIED —
   закрытая документация ФГИС, P1.3]`. Адресат: P6 (полная схема) + интеграционный дизайн вне волны».

---

## §D. Схема БД — носители переходов дословно

### D.1 §3.16 «Школьные переходы» — три таблицы

`RAG:— (repo-grounded: docs/03_Dev/Database_Schema (Edufy).md:1953–2068)`

**Заголовок:** «3.16 Школьные переходы `idt_school_enrollments`/`idt_student_transfers`/
`idt_enrollment_leaves` (M13; волна EDUFY-2 P2.4, DP-12)».

**`idt_school_enrollments`** — школьное зерно членства (новая):

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid | → users |
| `school_id` | uuid | → org_schools |
| `status` | string(20) = active | active/academic_leave/left (`SchoolEnrollmentStatus`, финал P6.3) |
| `education_form` | string(20) = full_time | full_time/part_time/distance/family/self_education (`EducationForm`, финал — юр-пакет + P6.3) |
| `entry_basis` | string(30) = initial | initial/transfer_in/re_enrollment (`EnrollmentEntryBasis`, финал P6.3) |
| `entry_order_ref` | string(100)? | — |
| `enrolled_at` | date | — |
| `exit_basis` | string(30)? | transfer/graduation/parent_decision/family_education/unknown/other/**school_decision** (additive, P3 FSM-04 §7 №3 — 273-ФЗ ст.61; `EnrollmentExitBasis`, финал P6.3, additive-расширяем) |
| `exit_order_ref` | string(100)? | — |
| `left_at` | date? | — |
| `is_active` | boolean = true | — |
| `created_at`/`updated_at` | timestamp | — |

Дословно после таблицы:
> `index(student_id, is_active)` · `index(school_id, status)`. БЕЗ безусловного
> `unique(student_id, school_id)` — повторное зачисление (новый эпизод) = новая строка.
> **Вердикт enforcement инв. 92 (P6.3, D12):** partial unique
> `unique(student_id, school_id) WHERE status IN ('active','academic_leave')` — единственность строки
> «активна ИЛИ в академотпуске» на уровне БД (`left`-строки вне индекса), совместимо с close+open.

**`idt_student_transfers`** — координатор перевода между школами (новая):

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid | → users |
| `from_school_id` | uuid? | → org_schools; NULL = донор вне платформы |
| `to_school_id` | uuid? | → org_schools; NULL = уход вовне |
| `from_enrollment_id` | uuid? | → idt_school_enrollments |
| `to_enrollment_id` | uuid? | → idt_school_enrollments |
| `status` | string(30) = draft | draft/pending_donor/pending_recipient/approved/completed/cancelled (`StudentTransferStatus`, **финализирован FSM-02**) |
| `initiated_by` | uuid | → users |
| `reason` | string(200)? | — |
| `requested_at` | timestamp | — |
| `completed_at` | timestamp? | — |
| `agreed_exit_date` | date? | **additive, P3 FSM-02 №1** — согласованная дата выхода донора |
| `exit_order_ref` | string(100)? | **additive, P3 FSM-02 №1** — реквизит выхода донора |
| `resolution_note` | string(200)? | **additive, P3 FSM-02 №2** — причина отказа приёмника/отмены |
| `created_at`/`updated_at` | timestamp | — |

> `index(student_id)` · `index(from_school_id, status)` · `index(to_school_id, status)`. Координатор
> процесса (состояние существует до/между enrollment-строками); членств не порождает (инв. 95).

**`idt_enrollment_leaves`** — эпизод академического отпуска (новая):
`id uuid PK · enrollment_id uuid → idt_school_enrollments · starts_at date · planned_until date? ·
ended_at date? · reason string(150)? · created_by uuid → users · created_at/updated_at timestamp`.
> `index(enrollment_id)`. Append-only: второй отпуск не затирает историю первого; продление = UPDATE
> `planned_until` + audit_log.

**Backfill-спека §3.16** существует (стр. 1984–2028), но **подлежит удалению P0.2** (F-64/F-29:
«удалить §3.16 backfill») — при проектировании P6 она уже не действует.

### D.2 §3.17 «Координатор-таблицы процессов» — три таблицы

`RAG:— (repo-grounded: docs/03_Dev/Database_Schema (Edufy).md:2070–2137)`

**Заголовок и оговорка (дословно):** «3.17 Координатор-таблицы процессов (M14; волна EDUFY-2 P3,
`99_PROCESS_COVERAGE.md` §4). Носители многошаговых процессов без структурного носителя (FSM-04/FSM-05
Delta-candidates «новая таблица», не optional). **Имена присвоены при транскрипции P6.2 (не заданы
явно в источнике — по конвенции соседних координаторов `idt_student_transfers`/`mkt_submissions`).**»

**`idt_student_expulsions`** (FSM-04 DC №1):
`id uuid PK · student_id uuid → users · school_id uuid → org_schools · enrollment_id uuid →
idt_school_enrollments · status string(20) [requested/in_review/approved/expelled/cancelled] ·
basis_hint string(20) [parent_decision/school_decision/graduation] · initiated_by uuid → users ·
reason string(200)? · requested_at timestamp · resolved_at timestamp? · created_at/updated_at`.
Индексов и уникальных ключей раздел НЕ называет.

**`org_class_transfers`** (FSM-05 DC №1):
`id uuid PK · student_id uuid → users · from_class_id uuid → org_classes · to_class_id uuid →
org_classes · status string(20) [requested/approved/completed/cancelled] · initiated_by uuid → users ·
reason string(200)? · requested_at timestamp · resolved_at timestamp? · created_at/updated_at`.
Индексов и уникальных ключей раздел НЕ называет. **`school_id` колонки НЕТ.**

**`idt_staff_verifications`** (FSM-20 DC №1):
`id uuid PK · school_staff_id uuid → idt_school_staff · status string(20) · request_id string(60)? ·
case_id string(60)? · reviewed_by uuid? → users · review_notes text? · resolved_at timestamp? ·
reused_from_verification_id uuid? → idt_staff_verifications (self) · documents jsonb? ·
created_at/updated_at`.
> Частичный уникальный индекс: `unique(school_staff_id) WHERE status NOT IN
> ('approved','rejected','withdrawn')`. Seed `set_definitions`:
> `ai.vetting_prescreen_hold_timeout_minutes` int (school) — таймаут-политика асинхронной резолюции
> `hold` (FSM-20 №2, реестр §3.12).

**Факт нумерации:** раздела `### 3.18` в БД-спеке НЕТ (`grep -c "^### 3.18" "docs/03_Dev/Database_Schema (Edufy).md"` → **0**);
после §3.17 сразу §3.19 (`mkt_`).

### D.3 §4 Каталог enum'ов — что есть и чего нет

`RAG:— (repo-grounded: docs/03_Dev/Database_Schema (Edufy).md:2275–2325)`

**Есть (дословные строки таблицы):**

| Enum | Значения |
|:--|:--|
| **SchoolEnrollmentStatus** (волна EDUFY-2, канон §5.1 74–102, финал P6.3) | active, academic_leave, left |
| **EducationForm** (волна EDUFY-2, финал — юр-пакет + P6.3) | full_time, part_time, distance, family, self_education |
| **EnrollmentEntryBasis** (волна EDUFY-2, финал P6.3) | initial, transfer_in, re_enrollment |
| **EnrollmentExitBasis** (финал P6.3, additive-расширяем) | transfer, graduation, parent_decision, family_education, unknown, other, **school_decision** (P3 FSM-04 №3) |
| **StudentTransferStatus** (**финализирован FSM-02**, P3) | draft, pending_donor, pending_recipient, approved, completed, cancelled |
| **ClassEnrollmentLeftReason** (финал P6.3) | year_end, class_transfer, school_transfer, academic_leave, withdrawal, attestation_end, **graduation** (P3 FSM-04 №2), **form_change** (P3 FSM-10 №1) |

**Реестр финализации (§4 подраздел, дословно) — строки фазы:**
- SchoolEnrollmentStatus — **финал** (P6.3, набор закрыт, дельт от провизорного нет).
- EducationForm — **частично финал**: «Базовый набор значений закрыт P6.3; юридическая компонента
  (какие поля/документы подтверждают форму, состав `verification`-контура) остаётся провизорной —
  **финал — юр-пакет** (P7, вне волны, D3)».
- EnrollmentEntryBasis — **финал**. EnrollmentExitBasis — **финал, additive-расширяем**.
  ClassEnrollmentLeftReason — **финал**. StudentTransferStatus — **финал (P3, FSM-02)**.

**НЕТ (греп `grep -c "StaffVerificationStatus\|ExpulsionStatus\|ClassTransferStatus"
"docs/03_Dev/Database_Schema (Edufy).md"` → 0):** каталог §4 не содержит enum'ов для
`idt_staff_verifications.status`, `idt_student_expulsions.status`, `org_class_transfers.status` —
все три статусные колонки описаны только прозой §3.17.

### D.4 §5 — инварианты 91–96 (DP-12) дословно

`RAG:— (repo-grounded: docs/03_Dev/Database_Schema (Edufy).md:2624–2638)`

> **DP-12 — школьные переходы:**
> 91. Двухзерновая модель членства: класс-членство (`idt_student_enrollments`) ⊂ школьное членство
>     (`idt_school_enrollments`, §3.16).
> 92. Школьный эпизод — close+open; ≤1 строки active/academic_leave per (student, school) — сервис
>     (per-таблица вердикт partial unique — P6.3 D12).
> 93. Академразрыв — состояние, не выход: школьная строка живёт (`status=academic_leave`),
>     класс-строки закрываются (`idt_enrollment_leaves` — эпизод, §3.16).
> 94. Перевод (`idt_student_transfers`) управляет только будущим (проекция инв. 55); матрица судеб
>     DP-12 §2.3 — исчерпывающий канон.
> 95. Координатор перевода ≠ членство: факты членства несут только enrollment-строки
>     (`idt_student_transfers` не порождает членств).
> 96. Непрерывность enrollment — вывод из смежности строк, не флаг.

Смежные, читаемые фазой:
> 74. Multi-school — платформенно легальное состояние; школьный контекст всегда извне, не «первым
>     членством».
> 75. ≤1 активного класс-enrollment per (student, school) в `idt_student_enrollments`; разные школы
>     не ограничены …
> 85. Членство в секции (`org_club_members`) — close+open; единственность активного — сервис
>     (per-таблица вердикт partial unique — P6.3 D12).
> 87. Права руководителя секции порождаются членством `org_club_staff`.

### D.5 §5 Enforcement-реестр — строки, относящиеся к переходам/членствам (дословно)

| № | Механизм | Носитель (design-указание) |
|:-:|:--|:--|
| 74 | сервис | Резолвер школьного контекста — явный параметр запроса/сессии, не «первое активное членство» |
| 75 | partial unique index | `idt_student_enrollments(student_id, school_id) WHERE is_active=true` (`school_id` — денорм-колонка §2, DP-01 D-B) — design-указание на будущую миграцию, as-is-колонки §1 не меняются этим item'ом |
| 85 | partial unique index | `org_club_members(club_id, student_id) WHERE is_active=true` — design-указание, см. также §3.15 |
| 91 | инвариант-тест схемы | Каждая активная строка `idt_student_enrollments` имеет `school_id` (денорм), равный `school_id` **активной строки** `idt_school_enrollments` того же `student_id` (кросс-табличный schema-тест) |
| 92 | partial unique index | `idt_school_enrollments(student_id, school_id) WHERE status IN ('active','academic_leave')` — design-указание, см. также §3.16 |
| 93 | сервис | Переход в `academic_leave` — единый сервис: школьная строка НЕ закрывается, класс-строки закрываются в той же операции |
| 94 | сервис | `idt_student_transfers` не мутирует прошлые enrollment-строки — управляет только открытием будущих (проекция инв. 55) |
| 95 | инвариант-тест схемы | Членство создаётся ТОЛЬКО enrollment-сервисом; `idt_student_transfers` не имеет прямого write-пути к `idt_school_enrollments`/`idt_student_enrollments` кроме связывающих `from_enrollment_id`/`to_enrollment_id` |
| 96 | сервис | Непрерывность — вычисляемое свойство сервиса чтения истории (смежность дат enrollment-строк), не отдельная колонка/флаг |

**Шапка реестра (дословно):** «Каждому канон-номеру — явная точка проверки, механизм СТРОГО из
закрытого набора D10 (сервис / partial unique index / инвариант-тест схемы / линтер deprecated-полей и
периметра / каталог-тест роли); критерий выбора — D12 («повторные строки допустимы, активная — одна» →
partial unique; платформенно-поведенческий класс → сервис/тест/линтер). Строк `[NEEDS DECISION]` — 0.»

**Заголовок реестра (дословно):** «Enforcement-реестр инвариантов **74–102** (P6.3, D10)» — инварианты
1–73 (в т.ч. инв. 9 close+open) механизма в реестре НЕ имеют; их достраивает P0.11.

**НЕТ enforcement-строк** для: `idt_student_expulsions`, `org_class_transfers`,
`idt_staff_verifications` — ни одного номера инварианта эти три таблицы не имеют вовсе
(реестр покрывает 74–102, среди которых их нет).

### D.6 §6 и §11 — волны

`RAG:— (repo-grounded: docs/03_Dev/Database_Schema (Edufy).md:2696–2708, 3007–3025)`

**§6 «Волны миграций» — таблицы переходов в ней ОТСУТСТВУЮТ.** Строки W1–W9 не содержат ни
`idt_school_enrollments`, ни `idt_student_transfers`, ни `idt_enrollment_leaves`, ни координаторов.

**§11 «Волна миграций EDUFY-2 (P2/P3/P4 — дополнение §6, реализация после P7)» — дословно:**

> Дополнительная волна W12 (после W1–W9, до W10/W11 контент-движка — независимые ветки) для дельт
> волны EDUFY-2. Реализация НЕ стартует до финализации провизорных enum + гейта D3/D13.
>
> | W12c | `idt_school_enrollments`/`idt_student_transfers`/`idt_enrollment_leaves` (§3.16) + additive as-is `idt_student_enrollments.left_reason` | W1, as-is `idt_student_enrollments` |
> | W12d | `idt_student_expulsions`/`org_class_transfers`/`idt_staff_verifications`/`mod_appeals` (§3.17/§3.5) | **W12c (enrollments), W5 (as-is `idt_school_staff`/`mod_sanctions`)** |

**Приписка:** «Циклических ссылок внутри W12 не обнаружено при транскрипции … **Детальная
топологическая проверка (паттерн §6/§9.7) — предусловие плана-потомка реализации (P7-roadmap), не
этого item'а.**»

**Греп-факт:** `grep -rn "trn_" --include="*.md" .` → **0 совпадений**. Префикса `trn_` в каноне
не существует: домен переходов живёт под `idt_` (+ один координатор под `org_`).

### D.7 §12 — связи волны (строки переходов, дословно)

| От | Тип | К | Описание |
|:---|:---|:---|:---|
| `idt_school_enrollments` | many-to-one | `users`, `org_schools` | Школьное зерно членства |
| `idt_school_enrollments` | one-to-many | `idt_enrollment_leaves` | Эпизоды академотпуска школьной строки |
| `idt_school_enrollments` | one-to-many (through) | `idt_student_transfers` (`from_enrollment_id`/`to_enrollment_id`) | Координатор перевода ссылается на школьные строки |
| `idt_student_transfers` | many-to-one | `org_schools` (`from_school_id`/`to_school_id`, nullable) | Донор/приёмник перевода |
| `idt_student_expulsions` | many-to-one | `idt_school_enrollments` | Координатор отчисления ссылается на закрываемую строку |
| `org_class_transfers` | many-to-one | `org_classes` (`from_class_id`/`to_class_id`) | Координатор внутришкольного перевода |
| `idt_staff_verifications` | many-to-one | `idt_school_staff` | Машина допуска учителя к роли |
| `idt_staff_verifications` | many-to-one (self) | `idt_staff_verifications` | Ре-скрин (`reused_from_verification_id`) |

### D.8 §0/§1/§2 — общие конвенции, релевантные фазе (дословно)

> - PK: `uuid` (`$table->uuid('id')->primary()`) — **версия не пинована** (правка P0.3: «uuid v7»).
> - Enum'ы: `string(N)` + PHP-enum в `app/Enums` (as-is паттерн `UserRole`), **НЕ pg-enum**.
> - Tenancy: `school_id` на каждой школьной таблице (денормализация допустима ради скоупинга и
>   индексов); `school_id NULL` = B2C-контур без школы.
> - Эволюция: **additive-only** (D3) … (снимается P0.2/F-61).
> - **Soft-delete / retention:** платформенный принцип — **ретроактивный автокаскад не существует
>   нигде** (инвариант 55) … Отзыв consent / санкция / erasure управляют ТОЛЬКО будущим.

**As-is класс-зерно (§1, стр. 694–713) дословно:**
`idt_student_enrollments`: `id uuid PK · student_id uuid → users cascadeOnDelete · class_id uuid →
org_classes cascadeOnDelete · enrolled_at date · left_at date? · is_active boolean=true ·
created_at timestamp?` (нет `updated_at`).
> Примечание: `unique(student_id, class_id)` — `idt_enrollments_student_class_unique`.
> **Вердикт enforcement инв. 75 (P6.3, D12):** partial unique `unique(student_id, school_id) WHERE
> is_active=true` — design-указание на будущую миграцию поверх денорм-колонки `school_id` …

**As-is `idt_school_staff` (§1, стр. 665–680):** `id uuid PK · user_id uuid → users cascadeOnDelete ·
school_id uuid → org_schools cascadeOnDelete · position string(100)? · hired_at date? · fired_at
date? · is_active boolean=true · created_at · updated_at`.
> Примечание: `unique(user_id, school_id)` — `idt_school_staff_user_school_unique`.

**§2 additive:** `idt_student_enrollments` `+school_id uuid? → org_schools` (DP-01 D-B, денормализация
из `class_id → org_classes.school_id`) и `+left_reason str(30)?` (значения см. §D.3).

**`org_classes` (§1):** `id · school_id · name string(50) · grade smallint? · year smallint ·
is_active boolean=true · created_at timestamp?` — «Нет `updated_at` — как в as-is».
**`org_schools` (§1):** ни одного поля «максимальный класс/уровень школы» (полный список: `ministry_id`,
`region_id`, `program_id`, `name`, `type string(50)`, `city`, `address`, `inn`, `contact_email`,
`contact_phone`, `plan`, `is_active`, `onboarded_at`, ts).

---

## §E. Владение модулями (19_MODULE_MAP.md)

`RAG:— (repo-grounded: plans/EDUFY-2/root/10_design/19_MODULE_MAP.md)`

**§1 реестр — строка владельца (дословно):**

> `Contingent` | членства и движение контингента: staff-членства, класс- и школа-enrollments
> (двухзерновая модель, инв. 91–96), переводы/академразрывы (FSM-01..FSM-10), верификация учителя
> (FSM-20) | M0 (членства) + §B | `idt_school_staff`, `idt_student_enrollments` (№22),
> `idt_school_enrollments` (№11), `idt_student_transfers` (№12), `idt_enrollment_leaves` (№13),
> `idt_staff_verifications` (P3) | statecraft (через Platform) | Platform, Identity, SchoolOrg

**§4 маппинг DP:** «DP-12 | переходы (данные) | `Contingent` | судьбы в чужих доменах — **событиями
процесса** (§3.1 п.3)».

**§5 приписка сущностей (дословно):** №11 `idt_school_enrollments` → Contingent; №12
`idt_student_transfers` → Contingent; №13 `idt_enrollment_leaves` → Contingent; №22
`idt_student_enrollments +left_reason` → Contingent.
Приписка дельт сверх P2 (дословно): «`idt_staff_verifications` → Contingent; `mod_appeals` →
Moderation; **координатор-таблицы FSM → владельцы соответствующих FSM (§4)**; … Сирот нет».

**Вывод по владению:**
- `idt_school_enrollments`, `idt_student_transfers`, `idt_enrollment_leaves`, `idt_staff_verifications`,
  `idt_student_enrollments`, `idt_school_staff` — владелец **назван поимённо: `Contingent`**.
- `idt_student_expulsions` — владелец назван **косвенно** («координатор-таблицы FSM → владельцы
  соответствующих FSM»; FSM-04 в §1 приписан Contingent). Явной строки в §5 НЕТ.
- **`org_class_transfers` — владелец НЕ назван поимённо.** Префикс `org_` историчен и по §1 принадлежит
  `SchoolOrg` («`org_*` (ядро; ИСКЛЮЧЕНИЯ: `org_club*` → Clubs; `org_ministries`,
  `org_school_ministry_history` → Government)»), но FSM-05 (владелец процесса) приписан `Contingent`.
  Правило §5 («координатор → владелец FSM») даёт Contingent, правило §1 (префикс) даёт SchoolOrg —
  **прямая коллизия правил владения**, см. §J-4. Гейт того же класса, что был у `edu_*` (D34/P0.9).
- **`org_class_group_members`** (носитель машины «подгруппа» FSM-05) — по §1 принадлежит `SchoolOrg`
  (`org_*` ядро, не в списке исключений). Значит машина B FSM-05 пишет в ЧУЖУЮ таблицу — запрещено
  §3.1 п.2 («Чужие таблицы неприкосновенны … запись только владельцем»).

**Правило стыков §3.1 п.3 (дословно) — несущее для всех Action фазы:**

> **Восходящие связи — событиями.** Координатор процесса (напр., перевод в `Contingent`) публикует
> доменные события шагов; домены-подписчики (Clubs/Social/Messenger) исполняют СВОИ судьбы по матрице
> DP-12 §2.3 идемпотентными обработчиками. Это явный смоделированный шаг процесса, не ретроактивный
> автокаскад (инв. 55 сохраняется).

**DAG (§2):** `Platform → Identity → Files → Billing → SchoolOrg → AiCore → Library → Contingent →
Timetable → Moderation → Tutoring → Journal → Social → Clubs → Messenger → Marketplace → Showcase →
ContentStudio → Analytics → Government → Notifications`.
`Contingent` стоит ЛЕВЕЕ `Moderation`, `Clubs`, `Social`, `Analytics` — то есть **не может зависеть
от них по Contracts**; только событиями (§3.1 п.3).

**Пакет `statecraft` (§3.2):** «`statecraft` | `Platform` | FSM-адаптер (Topology/Guard/Policy/
именованные рёбра …) | **Contingent (FSM-01..10, 20)**, Marketplace (FSM-03, submissions), Clubs
(членство), Moderation (FSM-21, апелляции)».
**Контр-факт репо (P1 §Inputs):** «`research/04` §4 (statecraft **не существует**)» → D21: минимальный
собственный движок в `Platform` (см. §F.2).

---

## §F. Публичная поверхность, которую фаза ОБЯЗАНА потреблять

### F.1 P1.4 — `Platform`-ядро (FSM-порт, tenancy, настройки, аудит)

`RAG:— (repo-grounded: plans/2026.08.06-EDUFY-BUILD/phases/P1.md item P1.4)`

**Точные имена контрактов (Scope Included / Files):**
`Platform\Contracts\TenantContext` · `Platform\Contracts\SettingsPort` ·
`Platform\Contracts\StateMachinePort` · `Platform\Contracts\AuditPort`.
Файлы: `Modules/Platform/src/Contracts/{TenantContext,SettingsPort,StateMachinePort,AuditPort}.php` ·
`Modules/Platform/src/Infrastructure/StateMachine/*.php` ·
`Modules/Platform/src/Infrastructure/Audit/*.php`.

**FSM-порт (блок (C), дословно):**
> `Platform\Contracts\StateMachinePort` + минимальная реализация: именованные рёбра `<process>.<verb>`,
> слои Guard/Policy по `00_FSM_PATTERN`, единственный путь записи статуса, контракт-тест «прямой
> `UPDATE status` вне ребра запрещён» (D21 — пакета `statecraft` не существует).

**Implementation Rules (дословно):** «FSM: НЕ изобретать «свой Temporal» — минимальный синхронный
движок (топология рёбер, Guard → Policy → Action, запись статуса единственным путём); реализация
помечается временной опорой в докблоке со ссылкой на D21.»
**Scope Excluded P1.4 (дословно):** «конкретные FSM-процессы и координаторы переходов (**P6**)»;
«durable-слой FSM (вне плана — `Ecosystem_Tech_Radar` числит его архитектурным долгом экосистемы)».

**Доказательный тест (г) P1.4:** «прямой `UPDATE status` вне именованного ребра проваливает
контракт-тест».

### F.2 P1.5 — шина доменных событий и outbox

`RAG:— (repo-grounded: plans/2026.08.06-EDUFY-BUILD/phases/P1.md item P1.5)`

**Точные имена (Files):** `Modules/Platform/src/Contracts/{DomainEvent,Cancellable,EventBus,EventRegistry}.php` ·
`Modules/Platform/src/Application/Events/{PublishDomainEvent,EventRegistryReader}.php` ·
`Modules/Platform/src/Infrastructure/Outbox/{OutboxWriter,OutboxRelay,DeadLetterStore,InboxDeduplicator}.php` ·
`Modules/Platform/src/Presentation/Console/RelaySweepCommand.php` ·
`Modules/Platform/resources/events-registry.(php|json)`.

**Конверт (дословно):** «`Platform\Contracts\DomainEvent` — базовый класс конверта: `eventId` (uuid v7),
`occurredAt`, school-контекст из `TenantContext`, `abstract static name(): string` (dotted-имя
`<module_short>.<entity>.<verb>`), версия схемы».

**Как публиковать (Implementation Rules, дословно):** «Публикация: доменная запись и строка outbox —
**одна транзакция**; отправка — только после коммита. Relay-sweep — **единственный** владелец ретраев …
Потребитель обязан быть идемпотентным: дедупликация по `event_id` до вызова обработчика … Гигиена
payload: ПДн в событие не попадают — только идентификаторы и enum-строки … Имя события — из единого
`module_short`-словаря (`<module_short>.<entity>.<verb>`), уникальность неймспейса сверяется по
реестру.»

Контракт `docs/03_Dev/design/contracts/domain-events-v1.md` — **производит P0.9**; шесть обязательных
частей: имя, версия, схема payload, гарантия доставки, идемпотентность, депрекация.

### F.3 P2 — публичная поверхность членств (то, что P6 потребляет напрямую)

`RAG:— (repo-grounded: plans/2026.08.06-EDUFY-BUILD/phases/P2.md items P2.2, P2.5)`

**Контракт (P2.5, дословно):** `Contingent\Contracts\EnrollmentService::activate(...)` — «публичный
вход с payload'ом (student, school, education_form, class?, entry_order_ref?, enrolled_at)».

**Файлы P2.5:** `Modules/Contingent/src/Contracts/EnrollmentService.php` ·
`Modules/Contingent/src/Application/Enrollment/ActivateEnrollment.php` ·
`Modules/Contingent/src/Domain/Fsm/EnrollmentMachine.php` ·
`Modules/Contingent/src/Domain/Fsm/Guards/*.php` · `Modules/Contingent/src/Domain/Events/*.php` ·
`tests/Arch/SingleWritePathTest.php`.

**Ребро:** `enrollment.activate` (формат `<process>.<verb>`), машина `enrollment` на
`StateMachinePort`.

**Доменное событие:** «доменное событие зачисления в реестре шины» — **точное имя класса и dotted-имя
события в P2 НЕ зафиксированы** (`grep` по P2.md даёт только «доменное событие зачисления»);
имя определяется контрактом `domain-events-v1.md` (P0.9). Это вход, который P6 обязана дождаться.

**Правило единственного write-пути (P2.5 Implementation Rules, дословно):** «Членство создаётся
**ТОЛЬКО** этим сервисом (инв. 95); **координаторы и фабрики продакшн-кода прямого пути к
enrollment-таблицам не имеют**. Смена статуса — только через именованное ребро; прямой `UPDATE status`
запрещён.»
→ Прямое следствие для P6: **все Action FSM-02/04/08/09/10, закрывающие и открывающие членства,
обязаны идти через `Contingent\Contracts\EnrollmentService` (либо его расширение), а не писать в
таблицы напрямую.** Расширение публичной поверхности — работа фазы P6.

**Таблицы, создаваемые P2.2 (Scope Included, дословно):** `users`, `idt_school_staff`,
`idt_parent_links`, `idt_consents` (+`school_id`, **без** `revoked_at`), `idt_student_enrollments`
(+`school_id`, +`left_reason`), `idt_school_enrollments`, **`idt_student_transfers`**,
**`idt_enrollment_leaves`**.
→ **Две из трёх таблиц §3.16 создаёт P2, а не P6.** P6 получает их готовыми.

**Enum, создаваемые P2.2:** `SchoolEnrollmentStatus`, `EducationForm`, `EnrollmentEntryBasis`,
`EnrollmentExitBasis`, `ClassEnrollmentLeftReason`, `StudentTransferStatus` — «в `Domain/Enums`
модуля-владельца, значения — §4 каталога (все помечены «финал»)».

**Partial-unique, ставимые P2.2 (дословно, с предикатами байт-в-байт):**
> инв. 75 `idt_student_enrollments(student_id, school_id) WHERE is_active = true`, инв. 92
> `idt_school_enrollments(student_id, school_id) WHERE status IN ('active','academic_leave')`, форма
> ключа класс-членства по P0.6/F-33 (`unique(student_id, class_id) WHERE is_active = true`)

**Паттерн close+open (D29):** P2 DoR называет его в списке решений — «D29 close+open как единственный
паттерн». P2.2 Code Guidance (дословно): «если вердикт P0.6 по `unique(student_id, class_id)` НЕ снял
reuse-UPDATE-паттерн DP-01 §2.1 — остановиться и эскалировать: **паттерн конфликтует с `leave.return`
FSM-08 («новая класс-строка»)**, выбирать сторону самостоятельно запрещено (D29)».

**Scope Excluded P2.2 (дословно):** «`idt_staff_verifications` (**P6**)». Scope Excluded P2.5:
«FSM-02 перевод, FSM-04 выбытие, FSM-05 внутришкольный, FSM-08 академотпуск, FSM-09 rollover, FSM-10
смена формы — **фаза P6**».

**Контекст и роли:** `Identity\Contracts\SchoolContextResolver` (P2.4), «контекстные роли P2.4»
(ученик ← `idt_student_enrollments`, родитель ← `idt_parent_links`, staff ← `idt_school_staff`).

### F.4 P5 — файлы и уведомления

`RAG:— (repo-grounded: plans/2026.08.06-EDUFY-BUILD/phases/P5.md items P5.1–P5.3)`

**Файлы (P5.1, дословно):**
`Files\Contracts`: `UploadFile`, `AttachFile`, `ResolveDownload`, `PublishFile`, `Hold`,
`ReleaseHold`, `HasAttachment`; порт `AttachableVisibility` (реализует модуль-владелец носителя) и
порт `AntivirusScanner`; **реестр `AttachableRegistry`** допустимых морф-целей + валидация при
привязке (**незарегистрированный тип отклоняется**).
Привязка — морфом `uuidMorphs(attachable)?` на `att_files`; правило D58: «`visibility` файла СУЖАЕТ и
никогда не расширяет видимость носителя».
Implementation Rules P5.1 (дословно): «FK у владельца легален только ДОПОЛНИТЕЛЬНО к морфу — файл без
`attachable` невидим для guard'а retention'а и обхода erasure. Незарегистрированный `attachable_type`
— отказ привязки».
→ Следствие для P6: любые сканы документов FSM-20 (`documents jsonb`) и файлы приказов должны
регистрироваться в `AttachableRegistry` и привязываться через `Files\Contracts::AttachFile`;
собственного файлового хранилища фаза не заводит.

**Уведомления (P5.2, дословно):** `Notifications\Contracts`:
`NotificationBus::notify(user, category, payload, school?)`, `PreferenceResolver`, порт `ChannelDriver`.
Enum `NotificationCategory` (12 значений §3.9), `NotificationChannel`.

**Маршрутизация (P5.3, дословно) — «расширяется строкой реестра, а не сервисом»:**
> (1) **реестр маршрутизации** «доменное событие → категория `ntf_` → правило получателей» как
> ДАННЫЕ (не цепочка `if`): зачисление активировано → `enrollment`; замена/перенос урока → `schedule`;
> оценка выставлена/исправлена и спор разрешён → `grades`; замечание по поведению → `behavior`;
> пропуск проставлен → `attendance`; ДЗ выдано и сдача проверена → `homework`;
> (2) подписчики на шине P1.5 с использованием inbox-дедупа (собственная ретрай-механика не заводится);
> …
> (7) тест полноты реестра: каждое значение `NotificationCategory` либо имеет источник-подписчика, либо
> помечено «волна не пришла» с адресатом (**P8–P13**).

Файлы реестра: `Modules/Notifications/src/Application/Routing/{EventRoutingRegistry.php,ResolveRecipients.php}` ·
`Modules/Notifications/resources/event-routing.php`.

**Прямое следствие для P6:** реестр P5.3 покрывает `enrollment` только для события зачисления
(FSM-01/P2). События фазы P6 (перевод/выбытие/отпуск/годовой переход/смена формы → `enrollment`;
внутришкольный перевод → `schedule`; верификация → `moderation`) в реестре P5.3 **не перечислены** —
P6 обязана дописать строки реестра (это и есть «расширяется строкой реестра, а не сервисом»), а
`moderation`/`schedule` как категории уже существуют в enum'е §3.9.

### F.5 Смежные фазы — что придёт ПОЗЖЕ P6

| Носитель, нужный Action'ам P6 | Фаза-владелец | Факт |
|:--|:--|:--|
| `org_club_members` (close школьных секций в `transfer.complete`, `expulsion.finalize`, `promotion.graduate`) | **P7** (`org_club*` + FSM-06) | `phases/P7.md`: «Срез WD-2: секции и кружки как first-class-домен» |
| `mod_sanctions` (Guard `vetting.fast_track_from_existing`) | **P10** (модерация на ModKit, FSM-21) | `phases/P10.md` Phase Context |
| ModKit/`PrescreenGate` (рёбра `vetting.start_prescreen`/`prescreen_*`) | **P10** (owner-модуль `Moderation`) | `19_MODULE_MAP.md` §3.2: «ModKit | `Moderation` … потребители — только через `PrescreenGate`» |
| `soc_`-членства донора close, `jrn_parent_digest` контекста B (пост-шаги матрицы §2.3) | **P10** (Social, Analytics) | `phases/P10.md` |
| `org_class_group_members` / school-scoped учебная группа (машина «подгруппа» FSM-05) | **P3** | `phases/P3.md`:101–102 «school-scoped учебную группу с составом (**обобщение `org_class_groups`/`org_class_group_members` по P0.8/F-39**)» |
| `gov_school_contingent_snapshots` (потребитель `entry_basis`/`exit_basis`) | **P13** | `phases/P13.md` Phase Context |

---

## §G. Находки аудита канона, относящиеся к фазе (тела ДОСЛОВНО)

`RAG:— (repo-grounded: plans/2026.08.06-EDUFY-BUILD/findings/canon-revision-audit.md)`

### G.1 F-33 `[Blocker]` `CONFIRMED` (severity судьями понижена до Major)

**Заголовок:** «As-is unique(student_id, class_id) сохранён как «опора §1» и делает невозможным
повторное членство в ТОМ ЖЕ классе (академотпуск/возврат), чего требует инв.9 (close+open, UPDATE
запрещён) — канон сам себе противоречит, разрешая DP-01 reuse-UPDATE вместо INSERT.»
- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:707
- **Сценарий отказа:** «Ученик уходит в академотпуск и возвращается в тот же класс того же года —
  unique(student_id,class_id) отклоняет INSERT новой строки; DP-01 §2.1 предписывает вместо этого
  UPDATE старой строки, стирая факт периода отсутствия — четвертная (инв.23) и контингент-счётчики
  (withdrawals_count) теряют эпизод.»
- **Что менять:** «Заменить unique(student_id,class_id) на партиальный unique(student_id,class_id)
  WHERE is_active=true и убрать reuse-UPDATE паттерн из DP-01 §2.1»
- **Вердикт судей (дословно):** «Воспроизведено дословно: §1 стр.707 сохраняет unique(student_id,
  class_id); DP-01 §2.1 FSM содержит ребро «Left --> Active: UPDATE та же строка (left_at=NULL,
  is_active=true) [повторное зачисление в ТОТ ЖЕ класс — unique(student_id, class_id) требует reuse
  строки, не INSERT]». DP-11 сц.1 сам называет этот ключ «анти-прецедентом». **Понижаю с Blocker:**
  школьный эпизод отпуска всё же имеет собственный носитель (idt_enrollment_leaves, §3.16), теряется
  класс-строчная история (left_reason/даты), а не факт отпуска целиком. … **Severity Blocker→Major**:
  на greenfield это замена одной строки индекса, а не архитектурный разворот».

### G.2 F-36 `[Major]` `CONFIRMED` — условный перевод

**Заголовок:** «Годовой переход смоделирован тремя исходами без состояния условного перевода с
академической задолженностью (273-ФЗ ст.58 ч.8-9) и её ликвидации в срок.»
- **Где:** `plans/EDUFY-2/root/10_design/processes/FSM-09_year-promotion.md`:61
- **Сценарий отказа:** «Ученик не аттестован по алгебре — школа обязана перевести условно с фиксацией
  срока ликвидации; в каноне доступно только promotion.promote, результат неотличим от обычного
  перевода — никто не может ответить, кто должен закрыть задолженность и когда истекает срок.»
- **Ссылка/источник:** «273-ФЗ ст.58 ч.5,8,9; FSM-09 §3-§4»
- **Что менять:** «Ввести состояние promoted_conditionally + носитель задолженности (предмет, срок,
  попытки/комиссия) с ребром «ликвидирована → retain»»
- **Вердикт судей (дословно):** «FSM-09 §3/§4: ровно три состояния (promoted/retained/graduated) и три
  ребра; **грep по всему 10_design/, delta-schema-v2 и БД-спеке не даёт ни одного упоминания условного
  перевода/академической задолженности**. Носителя срока ликвидации и попыток/комиссии нет; edge-cases
  §5 (7 шт.) этот случай не разбирают. … Носителя задолженности (предмет, срок ликвидации,
  попытки/комиссия) в БД-спеке нет ни в §3.3, ни в §3.16, ни в §3.17. Условный перевод действительно
  неотличим от обычного.»
- **`[UNVERIFIED]`-статус нормы:** канон 273-ФЗ ст. 58 ч. 8–9 НЕ цитирует ни в одном файле; норма
  приходит только из тела находки. Юр-верификация — обязательство P0.13 / P0.7 («только через RAG с
  URL и датой; без источника — `[UNVERIFIED]`»).

### G.3 F-37 `[Major]` `CONFIRMED` — ГИА и аттестат

**Заголовок:** «Выпуск смоделирован как закрытие двух строк членства: ГИА (допуск, результаты) и выдача
аттестата не имеют носителей нигде в каноне.»
- **Где:** `plans/EDUFY-2/root/10_design/processes/FSM-09_year-promotion.md`:80
- **Сценарий отказа:** «promotion.graduate не имеет guard'а по допуску к ГИА; ученик может быть
  переведён в graduated без допуска, а gov_school_contingent_snapshots (результаты ГИА/доля
  аттестатов) не может получить данные — их физически нет.»
- **Ссылка/источник:** «findings/P1-gov-reporting-integrations.md:57; 273-ФЗ ст.59»
- **Что менять:** «Завести носители допуска к ГИА, результатов экзаменов и выданного документа об
  образовании, повесить guard на ребро promotion.graduate»
- **Вердикт судей (дословно):** «Guard `promotion.graduate` — только «текущий класс последний»; **grep
  «ГИА|аттестат» по 10_design/ и БД-спеке — 0 попаданий**. При этом
  findings/P1-gov-reporting-integrations.md прямо перечисляет «Результаты ГИА / доля получивших
  аттестаты» как строку ОО-1 — то есть обязательство объявлено, носителя нет. … в БД-спеке носителей
  допуска/результатов экзаменов/документа об образовании нет (в §3.3 mark_kind несёт `exam`, но это
  отметка, не результат ГИА и не аттестат).»

### G.4 F-41 `[Major]` `CONFIRMED` — реестр приказов и личное дело

**Заголовок:** «Приказы о движении контингента живут как свободные строки entry_order_ref/
exit_order_ref (str(100)) — реестра приказов, личного дела и алфавитной книги нет вовсе.»
- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1966
- **Сценарий отказа:** «Приёмная школа запрашивает личное дело переведённого ученика — сформировать
  выгрузку не из чего; при проверке система не может показать документ приказа или кто его подписал.»
- **Ссылка/источник:** «FSM-02_school-transfer.md:184; 273-ФЗ ст.61»
- **Что менять:** «Ввести реестр приказов (номер, дата, тип, подписант, файл/подпись) с FK из
  enrollment-строк, предусмотреть выгрузку личного дела»
- **Вердикт судей (дословно):** «§3.16: entry_order_ref/exit_order_ref — string(100)?, без FK и без
  сущности приказа; idt_student_transfers добавляет ещё один такой же свободный exit_order_ref. Ни
  реестра приказов, ни личного дела, ни подписанта в §3 нет; backfill-спека сама пишет в это поле
  маркер 'backfill:<дата>', что подтверждает отсутствие типизации. … §3.17 координаторы
  (idt_student_expulsions/org_class_transfers) несут status/reason/initiated_by, но не документ и не
  подписанта. Отдельной таблицы приказов, личного дела и выгрузки дела в §3.14–§3.19 нет.»

### G.5 F-38 `[Major]` `CONFIRMED` — эпизод отсутствия (справка)

**Заголовок:** «Посещаемость существует только в зерне «урок×ученик»; пропуск по документу за ПЕРИОД
(справка) не имеет носителя-эпизода — требуется проставлять ~60 отдельных записей и файл на каждую.»
- **Вердикт судей (релевантная часть, дословно):** «Эпизода отсутствия за период нет ни в §3.3, ни в
  §3.16 (**idt_enrollment_leaves — только академотпуск школьного зерна**). Ретро-перепростановка после
  появления справки в каноне не описана.»
- **Значение для P6:** носитель `idt_enrollment_leaves` НЕ является носителем справки — не путать
  академотпуск с эпизодом отсутствия. Эпизод отсутствия достраивает P0.7 и реализует фаза P4/журнал
  (см. P5.1 п.10 — enforcement `jrn.excused_absence_requires_proof` через `Files\Contracts`).

### G.6 F-40 `[Major]` `CONFIRMED` — ОО-1 разделы 2/3 и строки ГИА

**Вердикт судей (релевантная часть, дословно):** «§3.14 gov_school_contingent_snapshots несёт
students_total/students_by_grade/admissions/withdrawals/graduates/staff_total + catch-all payload;
idt_school_staff (§1) — position/hired_at/fired_at/is_active, **без образования/категории/стажа/
нагрузки**; МТБ-сущностей нет.»
- **Значение для P6:** источник счётчиков движения — `entry_basis`/`exit_basis` §3.16 (DP-12 сц.3);
  кадровые атрибуты, которые логично было бы собирать при верификации учителя (FSM-20 `documents jsonb`),
  носителя не имеют.

### G.7 F-75 `[Major]` `CONFIRMED` — инв. 91 противоречит инв. 74/75 и FSM-02

**Заголовок:** «Предикат enforcement инв.91 предполагает РОВНО ОДНУ активную школьную строку у ученика,
что прямо противоречит инв.74/75 и канонизированному FSM-02 переходному двойному членству.»
- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2683
- **Сценарий отказа:** «Ученик переводится A→B: transfer.accept открывает активную строку B, донорская
  строка A ещё активна — у student_id две активные школьные строки; кросс-табличный тест инв.91 либо
  падает на легальном состоянии, либо пропускает реально сиротскую класс-строку.»
- **Что менять:** «Переформулировать инв.91 как экзистенциальный предикат «для каждой активной
  класс-строки существует активная школьная строка той же школы»»
- **Вердикт судей (дословно):** «Enforcement строка 91 дословно: «Каждая активная строка
  idt_student_enrollments имеет school_id (денорм), равный school_id **АКТИВНОЙ строки**
  idt_school_enrollments того же student_id» — единственное число и равенство. Инв.74 объявляет
  multi-school легальным, инв.75 ограничивает единственность только per (student, school), инв.92
  допускает по одной active-строке на каждую школу. Кросс-табличный schema-тест по этой формулировке на
  легальном multi-school состоянии неоднозначен. Переформулировка в экзистенциальный предикат в каноне
  отсутствует.»
- **Адресат правки:** P0.11 (Scope Included, F-75 дословно: «инв. 91 — экзистенциальный предикат «для
  каждой активной класс-строки существует активная школьная строка той же школы»»).

### G.8 F-21 / F-22 / F-23 / F-27 — структурные ограничения статусов и темпоральных строк

**F-21 `[Major]` `CONFIRMED`:** «Ни одного CHECK-ограничения на enum-статусах: все — string(N) без
домена, при этом собственные partial-unique-стражи (инв.92, инв.100) опираются на конкретные строковые
значения статуса.» Сценарий: «Любой путь записи вне PHP-enum … вставляет значение вне предиката
partial-unique — строка выпадает из индекса, и **у ученика появляются два активных школьных членства
одновременно**, что обнаруживается только при сверке контингента.»

**F-22 `[Major]` `CONFIRMED`:** «Состояние членств кодируется дважды — status И is_active — без
связывающего CHECK; partial-unique-индексы построены на разных из этих полей в разных таблицах.»
Сценарий (дословно): «отчисление в idt_school_enrollments (**status='left' без сброса is_active**)
освобождает слот partial-unique и даёт два активных школьных членства одновременно».
Вердикт судей: «§3.16 idt_school_enrollments: `status (active/academic_leave/left)` И `is_active
bool=true`; вердикт инв.92 строит partial unique на `WHERE status IN (…)`. **Разные носители в разных
таблицах — подтверждено дословно. Связывающего CHECK/generated column нет нигде.**»

**F-23 `[Major]` `CONFIRMED`:** «Темпоральные диапазоны close+open (org_school_ministry_history,
org_club_schedules, sch_timetable_entries, **idt_enrollment_leaves**) защищены только unique(ключ,
valid_from) — ни exclusion-constraint на перекрытие, ни partial-unique на «одна открытая строка».»
Вердикт судей: «**idt_enrollment_leaves (§3.16): только `index(enrollment_id)`.** Ни одного EXCLUDE
USING gist и ни одного partial unique WHERE valid_to IS NULL в каноне нет.»
→ Прямое следствие: Guard `leave.grant` («НЕТ уже открытого эпизода») держится ТОЛЬКО сервисом; гонка
двух параллельных `grant` даёт два открытых эпизода.

**F-27 `[Major]` `CONFIRMED`:** «Уникальные ключи построены на nullable-колонках … NULL не конфликтует
с NULL в Postgres, ограничение молча не действует для строк без period_id.» — тот же класс дефекта, что
у частичного unique `idt_staff_verifications(school_staff_id) WHERE status NOT IN (...)` при
нетипизированном `status`.

### G.9 F-19 / F-20 — возраст и ON DELETE (общие, влияют на фазу)

**F-19 `[Blocker]` `CONFIRMED`:** «Ни в одной таблице канона нет даты рождения/возраста …
предикаты невыразимы физически.» Вердикт судей: «`birth_date`/`birthdate`/«дата рождения» — 0
совпадений». Для FSM-04 это означает: юр-ценз 273-ФЗ ст. 61 «возраст 15+» невыразим Guard'ом даже после
снятия `[UNVERIFIED]` — до вердикта P0.6 (носитель `users.birth_date`).

**F-20 `[Blocker]` `CONFIRMED` (судьями → Major):** «Канон не задаёт политику ON DELETE ни для одной из
~80 новых таблиц §3, наследуя as-is cascadeOnDelete на users/org_schools/org_classes — каскад стирает
юридически значимую историю.» Вердикт судей: «Нотация §3 («`→ таблица` = FK») ON DELETE не несёт
вовсе». Для координаторов переходов (все ссылаются на `users`/`org_schools`/`org_classes`/
`idt_school_enrollments`) это означает: политика приходит из конвенции P0.6.

### G.10 F-86 `[Blocker]` `CONFIRMED` (судьями → Major) — вне периметра FSM-20, но зеркалит его

**Заголовок:** «Внешний руководитель секции (org_club_staff без idt_school_staff) получает персональные
данные и коммуникационный канал с чужими детьми без процедуры допуска: **vetting-машина есть только для
школьного staff (FSM-20) и авторов**, для club-staff — ни верификации, ни строки в матрице доступа, ни
роли в msg_policies.»
Вердикт судей: «`idt_staff_verifications` (§3.17) привязана строго к `idt_school_staff`».
**Адресат:** фаза P7 («машина допуска по образцу FSM-20», `phases/P7.md` Phase Context) — то есть
FSM-20, реализованный в P6, становится ОБРАЗЦОМ, тиражируемым P7. Это налагает на P6 требование
проектировать машину допуска переиспользуемо (но НЕ строить абстракцию под второго потребителя заранее —
Rule of Three, `19_MODULE_MAP.md` §6).

### G.11 F-77 `[Major]` `CONFIRMED` — enforcement только 74–102

«Enforcement-реестр построен только для инвариантов 74-102; для 1-73 точек проверки нет».
→ Инв. 9 (close+open класс-зерна), на который опираются ВСЕ Action'ы фазы, механизма в реестре не
имеет; достраивает P0.11.

---

## §H. Обязательства фаз P0, которые P6 обязана дождаться

`RAG:— (repo-grounded: plans/2026.08.06-EDUFY-BUILD/phases/P0.md)`

### H.1 P0.6 — «Ограничения схемы: дата рождения, ON DELETE, CHECK-домены, темпоральные ключи»

**Что фаза P6 получает (Scope Included, дословные фрагменты):**
- **F-19:** «`users.birth_date date?` либо person-атрибут identity-слоя, с CHECK; явно назначен
  носителем всей семьи возрастных инвариантов 4/28/31/37/72/82/98/101».
- **F-20:** «конвенция `RESTRICT`/`NO ACTION` по умолчанию; `CASCADE` — только для чисто подчинённых
  сущностей; для юр-значимых — запрет физического удаления родителя».
- **F-33:** «`unique(student_id, class_id)` → partial `WHERE is_active = true`; **убрать
  reuse-UPDATE-паттерн из DP-01 §2.1**».
- **F-21:** «CHECK `(status IN (…))` на статусных колонках-носителях partial-unique либо перевод в
  справочные таблицы с FK».
- **F-22:** «один носитель состояния; второй — generated column/предикат либо CHECK `is_active =
  (status IN (…))`».
- **F-23:** «для каждой close+open-таблицы: partial unique `WHERE valid_to IS NULL` + `EXCLUDE USING
  gist(key WITH =, daterange(valid_from, valid_to) WITH &&)`».

**Scope Excluded P0.6 (дословно):** «возрастные ПОРОГИ (числа) — юр-вопрос, `open-questions.md` OQ-3 и
P0.13; … partial-unique, вводимые как enforcement инвариантов 75/85/92 (P0.11 — здесь только структурная
форма ключа)».

**Implementation Rules (дословно, релевантное):** «Юридически значимые сущности (**членства, оценки,
приказы, консенты**, финансовые проводки) получают запрет физического удаления родителя — список таких
сущностей выписывается явно. Темпоральные ограничения (F-23) требуют расширения `btree_gist` —
зафиксировать как требование инфраструктуры §0.»
**If-then эскалация (дословно):** «если снятие `unique(student_id, class_id)` (F-33) обнаружит, что от
него зависит другой инвариант или паттерн DP — не менять его в одиночку … это меняет инв. 9/75.»

### H.2 P0.7 — «Дыры домена I: контингент и аттестация» — ГЛАВНЫЙ вход фазы P6

**Intent (дословно):** «Достроить в каноне носители, отсутствующие для обязательных школьных процессов:
условный перевод с академической задолженностью (273-ФЗ ст. 58 ч. 8–9), допуск к ГИА и выдача аттестата,
реестр приказов о движении контингента и личное дело, пропуск по документу за период (справка), кадровые
и МТБ-разделы отчёта ОО-1.»

**Scope Included (дословно, 5 позиций):**
> **F-36** (состояние `promoted_conditionally` в FSM-09 + носитель задолженности: предмет, срок,
> попытки/комиссия; ребро «ликвидирована → retain»), **F-37** (носители допуска к ГИА, результатов
> экзаменов и выданного документа об образовании; guard на ребро `promotion.graduate`), **F-41**
> (реестр приказов: номер, дата, тип, подписант, файл/подпись; FK из enrollment-строк; предусмотреть
> выгрузку личного дела), **F-38** (эпизод отсутствия: ученик, период, причина, документ;
> `jrn_attendance` выводится из него, включая ретро-применение), **F-40** (либо носители кадровых/
> МТБ-атрибутов и результатов ГИА, либо явное сужение обязательства ОО-1 до раздела 1 — вердикт с
> обоснованием).

**Scope Excluded P0.7 (дословно):** «организация учебного процесса (P0.8 …); k-анонимность и изоляция
гос-витрин (P0.12); юр-статус архивных сроков хранения (P0.13, F-112); **реализация FSM-координаторов
(фаза P6)**».

**Implementation Rules (дословно, несущее для P6):**
> Новые состояния и рёбра FSM оформляются СТРОГО по `00_FSM_PATTERN.md` (Topology/Guard/Policy/Action,
> «один путь записи») — паттерн существует и не переизобретается (D5). Новые таблицы вносятся в §3
> БД-спеки И регистрируются в реестре дельт `delta-schema-v2.md` с новым номером … **Каждый новый
> носитель получает: владельца-модуль (`19_MODULE_MAP.md`), политику `ON DELETE` по конвенции P0.6,
> инвариант(ы) в §5 с enforcement-точкой (D10 EDUFY-2).** Юр-обоснования (273-ФЗ ст. 58 ч. 8–9, порядок
> ГИА, номенклатура приказов) — **только через RAG с URL и датой**; без источника — `[UNVERIFIED]` и
> вопрос в `open-questions.md`.

**Code Guidance (дословно):** «если проектирование носителя ГИА/аттестата упирается в неизвестный
юр-порядок (формы документов, сроки, состав комиссии) — НЕ додумывать: зафиксировать `[UNVERIFIED]`,
вынести в `open-questions.md` и спроектировать носитель с точкой расширения; выдуманный юр-порядок в
каноне хуже отсутствующего. … Новые таблицы обязаны нести полный набор колонок (не «и т. п.»)».

**Deliverables (дословно):** «носители условного перевода, ГИА/аттестата, реестра приказов, эпизода
отсутствия; вердикт по ОО-1. … **Действительно ново:** 4–5 новых таблиц-носителей + состояние FSM +
инварианты к ним.»
**Validation (дословно):** «`grep -n 'promoted_conditionally' docs/03_Dev/design/processes/
FSM-09_year-promotion.md` — состояние введено».

**Итог для P6:** имена новых таблиц (реестр приказов, ГИА/аттестат, задолженность) **на момент этой
разведки НЕ существуют** — их называет P0.7. Фаза P6 обязана дождаться P0.7 и потреблять его имена, а не
изобретать свои.

### H.3 P0.11 — enforcement-реестр

**Что получает P6 (Scope Included, дословно):**
- **F-75:** «инв. 91 — экзистенциальный предикат «для каждой активной класс-строки существует активная
  школьная строка той же школы»».
- **F-77:** «достроить enforcement-реестр на 1–73, минимум 1–8, 25–38, 46–58, механизмом из набора D10».
- **F-81:** «проставить канон-номера inline в DP-11/DP-12 либо префиксовать локальные» — то есть
  TR-1..TR-6 получат канон-номера 91–96 прямо в тексте DP-12.

**Implementation Rules (дословно):** «Формат enforcement-точки — существующий (D10 EDUFY-2): для каждого
инварианта названы **механизм** … **место** (модуль-владелец, таблица/класс) и **как проверяется** …
инвариант, для которого механизм не находится, помечается явно «enforcement отсутствует, причина».»

### H.4 P0.13 — юр-ревизия (что относится к переходам)

Из 15 находок P0.13 **ни одна не адресована переходам/приказам/ГИА/аттестатам напрямую**. Релевантны
косвенно:
- **F-112** `PLAUSIBLE`: «требования «неизменяемый слепок + слот УКЭП + **архивные сроки 5/25 лет**»;
  отразить инвариантом в §5» — это единственная строка P0.13, касающаяся хранения документов
  (носитель — реестр приказов/личное дело P0.7).
- **F-105/F-106**: возрастные пороги и «отсутствие федерального возрастного порога» — вход для Guard'ов,
  где канон FSM-04 ссылается на «возраст 15+» (`[UNVERIFIED]`).
- **Scope Excluded P0.13 (дословно):** «принятие решений владельца (`open-questions.md` OQ-1..OQ-6 —
  item их ФОРМУЛИРУЕТ с юр-контекстом, но не закрывает)».

**Юр-обязательства DP-12 §6.1 (юр-грань форм обучения) адресованы «юр-пакету волны» + P3 FSM №8;
реестр финализации §4 отправляет юр-компоненту `EducationForm` в «юр-пакет (P7, вне волны, D3)»** — то
есть в терминах старого плана EDUFY-2, а не фазы P7 этого плана. **Адресат неоднозначен — см. §J-11.**

---

## §I. Настройки и юр-контур — что есть и чего нет

### I.1 Ключи `set_` (§3.12) — ноль ключей категории «переходы»

`RAG:— (repo-grounded: docs/03_Dev/Database_Schema (Edufy).md:1604–1690)`

**Категории `set_definitions.category` (дословно):**
`ai/journal/messaging/social/privacy/schedule/billing/identity/moderation/notifications/attachments/showcase`
— **категории «contingent»/«transitions»/«enrollment» в перечне НЕТ.**

**Единственные ключи реестра §3.12, читаемые процессами фазы:**

| key | category | тип | дефолт | уровни | примечание (дословно) |
|:--|:--|:--|:--|:--|:--|
| `idt.child_account_creation_mode` | identity | enum(admin_only/parent_self_service/hybrid) | hybrid | school | DP-01 — кто создаёт аккаунты детей при онбординге |
| `idt.enrollment_auto_close_on_archive` | identity | bool | true | school | DP-01 — автозакрытие enrollments при архивации класса |
| `idt.staff_termination_unassigns_subjects` | identity | bool | false | school | DP-01 — снимать ли уволенного учителя с активной нагрузки |

**Носитель уровней (§3.12 дословно):** `set_values` — `definition_key str(80) → set_definitions.key ·
uuidMorphs(scope) (org_schools/org_classes/users) · value jsonb · updated_by → users`,
`unique(definition_key, scope_type, scope_id)`.

**Ключ `ai.vetting_prescreen_hold_timeout_minutes` в реестре §3.12 ОТСУТСТВУЕТ.** Он упомянут только:
`plans/EDUFY-2/root/10_design/processes/FSM-20_teacher-vetting.md`:148,199 ·
`plans/EDUFY-2/root/10_design/processes/99_PROCESS_COVERAGE.md`:162 ·
`docs/03_Dev/Database_Schema (Edufy).md`:2136 (текст §3.17, со ссылкой «реестр §3.12» — которой в §3.12
нет). Греп: `grep -rn "vetting_prescreen_hold_timeout" --include="*.md" .` → **4 совпадения, ни одного в
таблице §3.12**.

**DP-12 §4.2 подтверждает ноль:** «Новых ключей нет (счётчик: 0)» (цитата целиком — §C.5 выше).

### I.2 Юр-контур `docs/03_Dev/Legal_Compliance.md` — переходов НЕТ

`RAG:— (repo-grounded: docs/03_Dev/Legal_Compliance.md, 182 строки, прочитан по заголовкам и грепом)`

Разделы: §1 Применимые режимы · §2 Overall risk · §3 Data inventory · §4 Data flow diagram ·
§5 Sub-processors · §6 ФЗ-152/ФЗ-242 чеклист · §7 User rights · §8 AI Act · §9 Pre-pilot gates ·
§10 Breach response · §11 Открытые вопросы для юриста · §12 Следующие шаги.

**Греп:** `grep -n "перевод\|отчисл\|зачисл\|приказ\|аттестат\|ГИА\|личное дело\|273\|архив\|срок
хранения\|контингент" docs/03_Dev/Legal_Compliance.md` → **1 совпадение**, и оно нерелевантно:
строка 121 «**Меры защиты** (приказ ФСТЭК/ФСБ для биометрии) — уровень защищённости УЗ, модель угроз».

**Вывод:** юр-документ репо НЕ содержит ни одной нормы о переходах, приказах, документах об образовании,
ГИА, сроках хранения личного дела и 273-ФЗ. Единственные юр-упоминания 273-ФЗ в каноне — внутри FSM-04
§1/§5 и FSM-10/DP-12 §6.1, все помечены **`[UNVERIFIED]` самим каноном**. Правку юр-слоя делает P0.13,
носители — P0.7.

### I.3 Сводка греп-нулей (отсутствие факта как факт)

| Команда | Результат |
|:--|:--|
| `grep -rn "trn_" --include="*.md" .` | **0** — префикса `trn_` в каноне не существует |
| `grep -cn "ГИА\|аттестат" "docs/03_Dev/Database_Schema (Edufy).md"` | **0** |
| `grep -rn "ГИА\|аттестат" plans/EDUFY-2/root/10_design/ \| wc -l` | **0** |
| `grep -rni "личное дело\|личного дела\|алфавитн" "docs/03_Dev/Database_Schema (Edufy).md" plans/EDUFY-2/root/10_design/ \| wc -l` | **0** |
| `grep -rni "условн[а-я]* перевод\|академическ[а-я]* задолженност" "docs/03_Dev/Database_Schema (Edufy).md" plans/EDUFY-2/root/10_design/ \| wc -l` | **0** |
| `grep -c "^### 3.18" "docs/03_Dev/Database_Schema (Edufy).md"` | **0** — раздела §3.18 нет, нумерация §3.17 → §3.19 |
| `grep -c "StaffVerificationStatus\|ExpulsionStatus\|ClassTransferStatus" "docs/03_Dev/Database_Schema (Edufy).md"` | **0** — enum'ов для трёх координаторов в §4 нет |
| `grep -n "vetting_prescreen_hold_timeout" в таблице §3.12` | **0** (ключ объявлен только прозой §3.17) |

---

## §J. Расхождения канона (вердикт-КАНДИДАТ; решает проектировщик фазы)

> Формат: суть · дословная цитата ОБЕИХ сторон конфликта · вердикт-кандидат. Разведка канон не правит
> (D5); вердикт — материал для `research/*` фазы, не решение.

### J-1. Носители условного перевода / ГИА / аттестата / приказов В СХЕМЕ ОТСУТСТВУЮТ ПОЛНОСТЬЮ — фаза не может их «реализовать», пока P0.7 не назовёт

- **Сторона A (Phase Context P6, дословно):** «Фаза реализует доменные носители, достроенные ревизией
  (P0.7): состояние условного перевода с академической задолженностью (273-ФЗ ст. 58 ч. 8–9), допуск к
  ГИА, результаты экзаменов и выданный документ об образовании, реестр приказов о движении контингента
  с личным делом.»
- **Сторона B (факт схемы):** греп по всей БД-спеке и всему `10_design/` даёт **0 совпадений** по
  «ГИА», «аттестат», «личное дело», «условный перевод», «академическая задолженность» (§I.3).
  Единственные носители — `entry_order_ref`/`exit_order_ref` `string(100)?` без FK (§D.1), и DP-12 §3
  их ЯВНО достаточными объявляет: «таблица «приказов» как сущность (сц.2 — `*_order_ref` достаточно)».
- **Вердикт-кандидат:** items P6.3/P6.4 несут ЖЁСТКОЕ предусловие «P0.7 закрыт»; в `Inputs` каждого
  такого item'а — точные имена таблиц из Deliverables P0.7, не изобретённые здесь. Если P0.7 выбрал
  «сузить обязательство» по какой-то позиции (F-40 такой выбор допускает явно) — соответствующий
  под-scope P6.4 снимается с записью вердикта, а не додумывается. Альтернатива (P6 проектирует носители
  сама) отклоняется: P0.7 Scope Excluded прямо оставляет P6 только «реализацию FSM-координаторов».

### J-2. DP-12 §3 deletion-test ЗАПРЕЩАЕТ реестр приказов, а P0.7/P6 его ТРЕБУЮТ

- **Сторона A (DP-12 §3, дословно):** «Что явно НЕ постулируется (deletion-test): **таблица «приказов»
  как сущность** (сц.2 — `*_order_ref` достаточно); … структуры смены города (сц.9 — частный случай
  перевода); event-log переходов … event-sourcing не вводится.»
- **Сторона B (P0.7 Scope Included, дословно):** «**F-41** (реестр приказов: номер, дата, тип,
  подписант, файл/подпись; FK из enrollment-строк; предусмотреть выгрузку личного дела)»; аудит F-41
  `CONFIRMED`: «Ни реестра приказов, ни личного дела, ни подписанта в §3 нет».
- **Вердикт-кандидат:** прямое противоречие ВНУТРИ канона; чинит его P0.7 (правка DP-12 §3 по якорю —
  DP-12 назван в `Files` item'а P0.7). Фаза P6 фиксирует расхождение как гейт: **если P0.7 не снял
  строку deletion-test DP-12 §3, реализация реестра приказов в P6 нарушит канон** — эскалация, а не
  самостоятельный выбор стороны. То же касается FSM-07: DP-12 §3 запрещает intake-сущность переезда, и
  FSM-07 §7 этот отказ подтверждает — P6 её НЕ вводит.

### J-3. `promotion.graduate` Guard физически невыразим: «максимальный уровень школы» не имеет носителя

- **Сторона A (FSM-09 §4, дословно):** Guard `promotion.graduate` — «текущий класс — последний класс
  школы (`org_classes.grade` = **максимальный уровень школы**)».
- **Сторона B (схема §1):** `org_schools` несёт `ministry_id, region_id, program_id, name, type
  string(50), city, address, inn, contact_email, contact_phone, plan, is_active, onboarded_at, ts` —
  поля «максимальный класс/уровень» НЕТ; `org_classes` несёт `grade smallint?` (nullable!).
- **Вердикт-кандидат (три варианта):** (а) вывести максимум как `MAX(org_classes.grade) WHERE
  school_id = X AND is_active` — Guard остаётся чистым предикатом над subject'ом, но зависит от
  фактического комплектования (школа без 11-х классов в этом году сделает 9-й «выпускным»);
  (б) добавить `org_schools.max_grade smallint?` — но новая колонка вне scope P6 (это P0.8 «организация
  учебного процесса» либо P0.7);
  (в) вывести из `org_schools.type` — невозможно: `type string(50)` без enum и без влияния на поведение
  (F-50 `PLAUSIBLE` дословно: «`org_schools.type` — нетипизированная строка без enum и без влияния на
  поведение»).
  Кандидат — (а) с явной записью ограничения + вопрос владельцу в `open-questions.md`; (б) — эскалация
  в P0.8, если владелец подтвердит потребность.

### J-4. Владелец `org_class_transfers` НЕ назван — коллизия двух правил владения (гейт класса D34/`edu_*`)

- **Сторона A (`19_MODULE_MAP.md` §1, дословно):** «`SchoolOrg` | орг-ядро школы … | `org_*` (ядро;
  ИСКЛЮЧЕНИЯ: `org_club*` → Clubs; `org_ministries`, `org_school_ministry_history` → Government)» —
  `org_class_transfers` в списке исключений НЕТ, значит по префиксу владелец — `SchoolOrg`.
- **Сторона B (`19_MODULE_MAP.md` §5, дословно):** «координатор-таблицы FSM → владельцы соответствующих
  FSM (§4)»; §1: «`Contingent` | … переводы/академразрывы (FSM-01..FSM-10) …».
- **Третий факт:** имя таблицы присвоено НЕ каноном процессов, а транскрипцией — §3.17 дословно: «Имена
  присвоены при транскрипции P6.2 (не заданы явно в источнике …)».
- **Вердикт-кандидат:** владелец — `Contingent` (правило §5 специфичнее правила префикса; прецедент —
  `org_club*` → Clubs, где префикс тоже историчен). Но правка карты — работа P0 (P0.15 «пересборка
  roadmap + карта модулей»), поэтому item P6.1 несёт гейт: если к моменту исполнения карта не назовёт
  владельца явно — **эскалация, а не самостоятельная приписка**. Альтернатива — переименовать таблицу в
  `idt_class_transfers` (снимает коллизию префикса вовсе); это правка §3.17, тоже P0.

### J-5. Машина «подгруппа» FSM-05 пишет в таблицу чужого модуля, и сама таблица меняется фазой P3

- **Сторона A (FSM-05 §1/§4, дословно):** «Машина «подгруппа»: `org_class_group_members` (простая
  таблица присутствия, БЕЗ статусной колонки — смена группы = DELETE старой строки + INSERT новой в одной
  транзакции)»; Action `class_transfer.execute` «инициирует `class_transfer.unassign_group` для всех
  активных подгрупп старого класса по имени».
- **Сторона B-1 (`19_MODULE_MAP.md` §3.1 п.2, дословно):** «**Чужие таблицы неприкосновенны.** Прямой
  доступ к таблице чужого модуля … запрещён в обе стороны — чтение через фасад/read-model владельца,
  **запись только владельцем**.» `org_class_group_members` по §1 принадлежит `SchoolOrg`.
- **Сторона B-2 (`phases/P3.md`:101–102, дословно):** P3 создаёт «school-scoped учебную группу с
  составом (**обобщение `org_class_groups`/`org_class_group_members` по P0.8/F-39**)» — то есть носитель
  машины B к моменту P6 может называться иначе и иметь другую форму (school-scoped, а не партиция класса).
- **Вердикт-кандидат:** машина «подгруппа» реализуется через публичный контракт модуля-владельца
  (`SchoolOrg\Contracts\...` — точное имя фиксирует P3), а не прямым DELETE/INSERT; item P6.1 читает
  Deliverables P3 и берёт оттуда фактическое имя носителя и его форму. Если после P0.8/F-39 группа
  стала school-scoped, Guard `assign_group` («`group.class_id` = текущий класс ученика») **теряет
  смысл** и требует переформулировки — расхождение адресуется P0.8/P3, фаза P6 его не переизобретает.
  Альтернатива (перенести владение `org_class_group_members` в Contingent) отклоняется: DAG ставит
  `SchoolOrg` левее `Contingent`, перенос владения — правка карты (P0).

### J-6. Action'ы трёх процессов закрывают `org_club_members`, а домен секций приходит фазой P7 (ПОСЛЕ P6)

- **Сторона A (FSM-02 §4 `transfer.complete`, FSM-04 §4 `expulsion.finalize`, FSM-09 §4
  `promotion.graduate` — дословно, общая формула):** «ШКОЛЬНЫЕ секции донора `org_club_members` — close
  шагом процесса, внешкольные не трогаются (DP-11 сц.8, инв. 85)».
- **Сторона B (`phases/P7.md` Phase Context, дословно):** «Срез WD-2: секции и кружки как
  first-class-домен — клубы, руководители …, членства, сетка и занятия, посещаемость. Инварианты 85–90.»
  Фаза P7 идёт ПОСЛЕ P6. §11 схемы: `org_club*` — под-волна W12b, `idt_school_enrollments` — W12c.
- **Вердикт-кандидат:** Action'ы фазы P6 НЕ вызывают `Clubs` напрямую (это и запрещено DAG'ом:
  `Contingent` левее `Clubs`) — они **публикуют доменное событие** (`19_MODULE_MAP.md` §3.1 п.3
  дословно: «домены-подписчики (Clubs/Social/Messenger) исполняют СВОИ судьбы по матрице DP-12 §2.3
  идемпотентными обработчиками»). Подписчик появляется в P7 (секции), P10 (soc/digest). P6 обязана:
  (1) опубликовать событие с payload'ом, достаточным для матрицы §2.3; (2) зафиксировать в Phase
  Handoff явное обязательство P7/P10 подписаться; (3) НЕ помечать соответствующие AC зелёными как
  «судьбы исполнены» — исполнены будут после P7/P10. Формулировка «close шагом процесса» в спеках
  означает «шаг процесса, а не автокаскад», а не «синхронный write из Contingent».

### J-7. FSM-20 Guard `fast_track_from_existing` и рёбра пре-скрина зависят от фазы P10

- **Сторона A (FSM-20 §4, дословно):** Guard `vetting.fast_track_from_existing` — «НЕТ активной санкции
  `mod_sanctions(kind IN (teaching_suspension, platform_ban), status=active)` у заявителя (кросс-стык
  `FSM-21_teacher-sanctions.md`)»; рёбра `vetting.start_prescreen`/`prescreen_*` — «синхронный вызов
  `PrescreenRequest`» по контракту `sockit.moderation.prescreen` v1.1.
- **Сторона B (§11 схемы, дословно):** «W12d | `idt_student_expulsions`/`org_class_transfers`/
  `idt_staff_verifications`/`mod_appeals` (§3.17/§3.5) | W12c (enrollments), **W5 (as-is
  `idt_school_staff`/`mod_sanctions`)**». `mod_` — волна W5 → фаза **P10**. Owner ModKit — модуль
  `Moderation` (§3.2 карты), тоже P10. DAG: `Moderation` стоит ПРАВЕЕ `Contingent` — прямой вызов
  запрещён.
- **Вердикт-кандидат:** (а) `Contingent` объявляет ПОРТ (`Contingent\Contracts\SanctionGate` или
  аналог) и порт пре-скрина; реализация приходит в P10, до неё — deny-by-default для fast-track
  (безопасный дефолт: без возможности проверить санкцию fast-track не выдаётся, заявитель идёт полным
  циклом `submit → …`) и «пре-скрин не сконфигурирован» → заявка остаётся в `submitted`/переходит в
  `in_review` с флагом «пре-скрин не завершён» (форма безопасного дефолта уже названа FSM-20 edge-case 2
  для таймаута hold). (б) Альтернатива — перенести FSM-20 целиком в P10: отклоняется, Phase Context P6
  прямо включает FSM-20, а `idt_staff_verifications` приписана `Contingent`.
  **Расхождение волн (W12d требует W5) с порядком фаз (P6 < P10) — самостоятельный факт для P0.15
  (пересборка roadmap).**

### J-8. Четыре таблицы переходов не несут `school_id` — выпадают из инв. 7 и tenancy-скоупа

- **Сторона A (§0 конвенции, дословно):** «Tenancy: `school_id` на каждой школьной таблице
  (денормализация допустима ради скоупинга и индексов)»; инв. 7 (§5): «все школьные таблицы фильтруются
  по `school_id` на уровне query-скоупа»; P1.4 заводит arch-тест «каждая модель с колонкой `school_id`
  применяет глобальный скоуп».
- **Сторона B (§3.16/§3.17, перечни полей — полные):** `idt_student_transfers` — колонки `school_id`
  НЕТ (есть `from_school_id?`/`to_school_id?`, обе nullable); `idt_enrollment_leaves` — НЕТ;
  `org_class_transfers` — НЕТ; `idt_staff_verifications` — НЕТ. Есть только у
  `idt_school_enrollments` и `idt_student_expulsions`.
- **Вердикт-кандидат:** прецедент уже отработан фазами P3/P4 (паттерн D37/D42: «денорм `school_id` +
  тест согласованности с родителем»; P5 применил его к `notifications`). Кандидат: добавить денорм
  `school_id` в `idt_enrollment_leaves` (от `enrollment.school_id`), `org_class_transfers` (от
  `from_class.school_id`), `idt_staff_verifications` (от `school_staff.school_id`) первичной миграцией
  фазы + тест согласованности. Для `idt_student_transfers` денорм невозможен по существу (строка
  принадлежит ДВУМ школам либо одной внешней) — кандидат: **зарегистрированное исключение инв. 7 в
  allowlist arch-теста** (прецедент D52 фазы P5 для `ntf_preferences`) с явным правилом видимости
  «строка видна школе, если её id совпадает с `from_school_id` ИЛИ `to_school_id`». Гейт: форма
  исключения — вердикт P0.10 (мультитенантность), фаза не изобретает.

### J-9. `status` × `is_active` на `idt_school_enrollments`: partial-unique инв. 92 обходится штатным Action'ом

- **Сторона A (§3.16, дословно):** таблица несёт И `status string(20) = active` (active/academic_leave/
  left), И `is_active boolean = true`; вердикт enforcement инв. 92 строит partial unique на
  `WHERE status IN ('active','academic_leave')`.
- **Сторона B (F-22 `CONFIRMED`, дословно):** «отчисление в idt_school_enrollments (**status='left' без
  сброса is_active**) освобождает слот partial-unique и даёт два активных школьных членства
  одновременно»; «**Связывающего CHECK/generated column нет нигде.**» При этом Guard'ы FSM-02
  (`donor_release`: «`from_enrollment_id` указывает на строку `is_active=true`») и FSM-04 (`finalize`:
  «школьная строка ещё `is_active=true`») читают именно `is_active`, а инв. 92 — `status`.
- **Вердикт-кандидат:** до реализации фазы обязателен вердикт P0.6/F-22 («один носитель состояния;
  второй — generated column/предикат либо CHECK `is_active = (status IN (…))`»). Фаза P6 не выбирает
  сторону сама (это меняет предикаты partial-unique, которые уже ставит P2.2 байт-в-байт). Item фазы
  несёт контракт-тест: «после `transfer.complete`/`expulsion.finalize` строка имеет `status='left'` И
  `is_active=false` одновременно» — независимо от выбранного каноном механизма.

### J-10. Guard `leave.grant` («нет открытого эпизода») не имеет ни одного DB-стража

- **Сторона A (FSM-08 §4, дословно):** Guard `leave.grant` — «НЕТ уже открытого эпизода
  (`idt_enrollment_leaves` без `ended_at`) на этом членстве»; AC-2 требует отказа Guard'а.
- **Сторона B (§3.16, дословно):** «`index(enrollment_id)`» — единственный индекс; F-23 `CONFIRMED`:
  «**idt_enrollment_leaves (§3.16): только `index(enrollment_id)`.** Ни одного EXCLUDE USING gist и ни
  одного partial unique WHERE valid_to IS NULL в каноне нет.»
- **Вердикт-кандидат:** partial `unique(enrollment_id) WHERE ended_at IS NULL` первичной миграцией фазы
  (D12-критерий сработал: «повторные строки допустимы, активная — одна» → partial unique), плюс, если
  P0.6 внедрил `btree_gist`, `EXCLUDE USING gist(enrollment_id WITH =, daterange(starts_at,
  COALESCE(ended_at,'infinity')) WITH &&)` — точную форму называет P0.6/F-23. Фаза берёт форму оттуда,
  а не изобретает.

### J-11. `basis_hint` координатора выбытия несёт 3 значения, а Action `approve` детерминирует 5–6

- **Сторона A (§3.17, дословно):** `idt_student_expulsions.basis_hint string(20)` —
  «parent_decision/school_decision/graduation».
- **Сторона B (FSM-04 §4, дословно):** «Выбор итогового `exit_basis` — Guard-независимая детерминация в
  Action `approve`, **по `basis_hint` заявки**: `parent_decision` …, `school_decision` …, `graduation` …,
  `family_education` (переход на семейную форму без выбытия …), `unknown` (адрес выбытия неизвестен …)».
  Пять веток из `basis_hint`, где значений только три; `EnrollmentExitBasis` §4 несёт семь.
- **Вердикт-кандидат:** `basis_hint` расширяется до значений `parent_decision/school_decision/
  graduation/family_education/unknown/other` (то есть становится `EnrollmentExitBasis` минус
  `transfer`, который «этим процессом НЕ ставится никогда»). Альтернатива — сделать `basis_hint`
  типом `EnrollmentExitBasis` с CHECK «`basis_hint <> 'transfer'`» (даёт единый источник значений, как
  требует P0.6: «Запрещено вводить CHECK-домены дублирующим списком значений там, где enum уже
  финализирован»). Правка §3.17 — канон, то есть P0 (или явное расширение в рамках реализации фазы с
  записью в D-лог); фаза не выбирает молча.

### J-12. Терминал FSM-05 назван `reassigned`, а координатор в схеме — `completed`

- **Сторона A (FSM-05 §3.1, дословно):** состояния машины «класс» — `enrolled`/`requested`/`approved`/
  **`reassigned`** (терминал)/`cancelled`; ребро `class_transfer.execute` ведёт в `reassigned`.
- **Сторона B (§3.17, дословно):** `org_class_transfers.status string(20)` — «носитель машины FSM-05:
  requested/approved/**completed**/cancelled».
- **Вердикт-кандидат:** значение приводится к `reassigned` (источник — FSM-спека, которая для §3.17
  является источником, а имена присвоены транскрипцией P6.2 «не заданы явно в источнике»). Альтернатива
  (принять `completed` и поправить FSM-05) хуже: имя ребра `execute` и семантика «переназначен» уже
  зафиксированы AC-1. Правка §3.17 — канон (P0), но расхождение обязано быть зафиксировано до кодинга,
  иначе enum координатора разойдётся со спекой.

### J-13. Три координатора не имеют ни enum'а в §4, ни инварианта, ни enforcement-точки

- **Сторона A (§4 каталога):** греп `StaffVerificationStatus|ExpulsionStatus|ClassTransferStatus` →
  **0**; статусы описаны только прозой §3.17.
- **Сторона B (§0 конвенции, дословно):** «Enum'ы: `string(N)` + PHP-enum в `app/Enums` … НЕ pg-enum»;
  F-21 `CONFIRMED`: partial-unique `idt_staff_verifications(school_staff_id) WHERE status NOT IN
  ('approved','rejected','withdrawn')` строится на строковых литералах без домена, «любое значение вне
  списка выпадает из partial-unique молча»; P0.6/F-21 требует «CHECK `(status IN (…))` на статусных
  колонках-носителях partial-unique»; enforcement-реестр покрывает только 74–102, среди которых этих
  таблиц нет.
- **Вердикт-кандидат:** фаза заводит три PHP-enum'а (`ExpulsionStatus` = значения FSM-04 §3;
  `ClassTransferStatus` = значения FSM-05 §3.1 с учётом J-12; `StaffVerificationStatus` = 8 значений
  FSM-20 §3.1) + CHECK-домены из ЕДИНОГО источника (enum) по правилу P0.6, и адресует внесение их в
  каталог §4 долгом P0.15 (прецедент: P5 §J-7 сделал ровно так для `AttachmentKind`/`ScanStatus`/
  `FileVisibility`). Инварианты и enforcement-точки для координаторов — вход P0.11 (достройка 1–73 не
  покрывает новые номера; нужен явный вердикт «новые номера не заводятся, механизм — контракт-тест
  единственного пути записи»).

### J-14. FSM-04: у состояния `expelled` ДВА носителя одновременно

- **Сторона A (FSM-04 §3, дословно):** «`expelled` | `idt_school_enrollments.status=left` +
  `exit_basis`, `exit_order_ref`, `left_at` | членство закрыто, процесс завершён | **да**».
- **Сторона B (§3.17, дословно):** `idt_student_expulsions.status` — «носитель машины FSM-04:
  requested/in_review/approved/**expelled**/cancelled».
- **Вердикт-кандидат:** носитель машины — **координатор** (`idt_student_expulsions.status`), членство —
  ЭФФЕКТ Action'а `finalize`; иначе нарушается инв. 95 в его расширенном прочтении («координатор ≠
  членство») и появляются два источника истины о завершённости процесса. Контракт-тест: `status='expelled'`
  координатора ⇔ связанная `idt_school_enrollments.status='left'`. Спека FSM-04 §3 писалась ДО появления
  координатора в схеме (тогда «носителя нет → Delta-candidate №1») — расхождение историческое, не
  содержательное.

### J-15. `relocation.classify` пишет только в `audit_log` — не проходит проверку «носитель состояния»

- **Сторона A (00_FSM_PATTERN §4, дословно):** «Каждое состояние имеет носителя `таблица.поле=значение`
  либо строку в Delta-candidates. «Где-то в схеме» не принимается».
- **Сторона B (FSM-07 §6, дословно):** «Факт классификации | `audit_log` (запись `relocation.classify`,
  `category=enrollment`) | канон §1 (as-is)»; §7: «Намеренно НЕ предлагается … отдельная intake-сущность».
  При этом `audit_log` в as-is-виде **исчезает с greenfield-сбросом** (F-87, вердикт судей частично
  опроверг: «§1 стр.1112-1126 даёт полный столбцовый реестр колонок audit_log»), а аудит-контур v2
  проектируется заново в P1.4 (блок D): «`Platform\Contracts\AuditPort` + механизм записи read-события».
- **Вердикт-кандидат:** FSM-07 реализуется БЕЗ собственной таблицы — через `AuditPort` с
  зарезервированным именем действия `relocation.classify`. Формально это «состояние без структурного
  носителя», что канон допускает только маршрутизирующему процессу (FSM-07 §10 отметка 5 дословно:
  «`[*]` без носителя (не состояние-факт); Delta-candidate №1 явно обосновывает отказ от нового
  носителя»). Альтернатива (не реализовывать FSM-07 отдельным item'ом, а описать как документированный
  сценарий поверх FSM-02/FSM-10) — экономнее и не противоречит канону; выбор за проектировщиком.
  Проверяемый минимум при любом варианте: запись в аудит + AC-4/AC-5 (отказ Policy/Guard).

### J-16. Реестр маршрутизации уведомлений P5.3 не знает событий фазы P6

- **Сторона A (P5.3 Scope Included, дословно):** перечислены источники ровно шести категорий:
  «зачисление активировано → `enrollment`; замена/перенос урока → `schedule`; оценка … → `grades`;
  замечание … → `behavior`; пропуск … → `attendance`; ДЗ … → `homework`»; плюс «(7) тест полноты
  реестра: каждое значение `NotificationCategory` либо имеет источник-подписчика, либо помечено «волна
  не пришла» с адресатом (P8–P13)».
- **Сторона B (Action'ы восьми спек):** требуют `ntf_` `category=enrollment` (перевод, выбытие,
  отпуск, годовой переход, смена формы), `category=schedule` (внутришкольный перевод — обе машины),
  `category=moderation` (верификация учителя). Категория `moderation` в списке P5.3 помечена как
  «волна не пришла» с адресатом P8–P13 — то есть **P6 в адресатах не назван**.
- **Вердикт-кандидат:** каждый item фазы, публикующий доменное событие, дописывает строку в
  `Modules/Notifications/resources/event-routing.php` (расширение реестра ДАННЫМИ, не сервисом — прямая
  формулировка P5.3) и правило получателей; сервис `Notifications` фазой не правится. Тест полноты
  реестра P5.3 после P6 обязан показать `moderation` покрытой (источник — FSM-20), а не «волна не
  пришла». Расхождение адресатов («P8–P13» вместо «P6») — фактическая неточность P5.3; фиксируется в
  Phase Handoff, канон P5 фазой не правится.

### J-17. Волна W12d требует W5, но фаза P6 идёт до фазы P10 — топология волн и порядок фаз разошлись

- **Сторона A (§11, дословно):** «W12d | `idt_student_expulsions`/`org_class_transfers`/
  `idt_staff_verifications`/`mod_appeals` (§3.17/§3.5) | W12c (enrollments), **W5** (as-is
  `idt_school_staff`/`mod_sanctions`)»; «Детальная топологическая проверка … — предусловие плана-потомка
  реализации (P7-roadmap), **не этого item'а**».
- **Сторона B (порядок фаз плана):** P6 (координаторы переходов + FSM-20) идёт до P7 (секции) и P10
  (модерация/`mod_`). Также §6 «Волны миграций» вообще не содержит строки для таблиц переходов —
  греп `trn_` → 0, §6 их не упоминает.
- **Вердикт-кандидат:** расхождение принадлежит P0.15 («Пересборка roadmap волн»), где F-66 уже
  зарегистрирована («Вся дельта волны вынесена в приставную волну W12 … порядок под-волн W12a-W12f не
  согласован с источниками данных»). Фаза P6 обязана: (1) отделить `mod_appeals` (не её; P10);
  (2) для `idt_staff_verifications` заявить зависимость от `mod_sanctions` как ПОРТ, а не как FK
  (FK на таблицу будущей фазы невозможен); (3) зафиксировать в Phase Handoff, что реальная волна фазы —
  W12c-хвост + W12d-часть, а не W12d целиком.

### J-18. `EducationForm` «частично финал»: юр-компонента адресована «P7, вне волны» — адресат в новом плане не определён

- **Сторона A (§4 реестр финализации, дословно):** «EducationForm | **частично финал** | Базовый набор
  значений закрыт P6.3; юридическая компонента (какие поля/документы подтверждают форму, состав
  `verification`-контура) остаётся провизорной — **финал — юр-пакет** (P7, вне волны, D3)».
- **Сторона B (P2.2 Scope Excluded, дословно):** «юр-валидация `EducationForm` (D8 донора — **за
  юр-пакетом**)»; P0.13 Scope Included юр-пакета — 15 находок, среди которых `EducationForm` НЕ
  фигурирует; DP-12 §6.1 адресует вопрос «юр-пакету волны + P3 FSM №8».
- **Вердикт-кандидат:** «P7» в §4 — фаза старого плана EDUFY-2, а не фаза P7 этого плана; после
  консолидации (P0.1) адресат обязан быть переписан. Фаза P6 реализует FSM-10 на базовом наборе из пяти
  значений (он «закрыт») и НЕ вводит валидацию документов формы; вопрос «какие документы подтверждают
  `family`/`self_education`» выносится в `open-questions.md` с адресатом P0.13 (либо владельцу).
  Проверяемый минимум: `form.switch_to_alternative` не требует документа Guard'ом (канон его не требует),
  но код оставляет точку расширения.

### J-19. Guard FSM-04 ссылается на возрастной ценз 273-ФЗ ст. 61, невыразимый до P0.6

- **Сторона A (FSM-04 §1/edge-case 4, дословно):** «Юр-грань дисциплинарного отчисления (273-ФЗ ст. 61:
  **возраст 15+**, согласование комиссии …) — `[UNVERIFIED]`, адресат юр-пакет волны … Guard `finalize`
  проверяет только целостность членства, не юридическую полноту решения».
- **Сторона B (F-19 `CONFIRMED`, дословно):** «`birth_date`/`birthdate`/«дата рождения» — **0
  совпадений**» в каноне; P0.6 вводит носитель, P0.13 — пороги («возрастные ПОРОГИ (числа) — юр-вопрос,
  OQ-3 и P0.13»).
- **Вердикт-кандидат:** канон САМ снимает требование с Guard'а («структурно эта FSM её не блокирует») —
  фаза P6 Guard'ом возраст НЕ проверяет и это не дефект. Но `basis_hint='school_decision'` заслуживает
  явного места фиксации «согласование получено» (сейчас — только текст Guard'а `approve`: «для
  `school_decision` — согласование получено (`[UNVERIFIED]`, юр-пакет)», носителя нет). Кандидат:
  nullable-поле-примечание на координаторе либо `reason`; полноценный носитель согласований — вопрос
  владельцу, не изобретение фазы.

### J-20. Матрица судеб §2.3 покрывает ТОЛЬКО кросс-школьный перевод; FSM-04/09 закрывают членства «по аналогии»

- **Сторона A (00_FSM_PATTERN §4, дословно):** «Судьбы данных при переходах — по матрице DP-12 §2.3
  (исчерпывающий канон): сущность вне матрицы по умолчанию НЕ затрагивается; «перенесём заодно»
  запрещено (инв. 94).»
- **Сторона B (FSM-04 §1, дословно):** «членство в секциях при выбытии — закрывается ШАГОМ этого процесса
  (Action `expulsion.finalize`, **по аналогии с матрицей DP-12 §2.3, донорская сторона**), не отдельным
  FSM»; FSM-05 §10 отметка 14: «Судьбы данных сверены (**DP-12 §2.3 не покрывает внутришкольный перевод**
  — матрица там о кросс-школьном; здесь судьбы решены прямо в Action `execute`/§6)».
- **Вердикт-кандидат:** «по аналогии» — не «исчерпывающий канон». Фаза P6 обязана для FSM-04 и FSM-09
  выписать ЯВНЫЙ перечень судеб (какие события публикуются, какие сущности НЕ затрагиваются) в
  Deliverables item'а и адресовать расширение матрицы DP-12 §2.3 долгом P0.15 — иначе каждый следующий
  подписчик будет догадываться, применима ли к нему «донорская сторона». Альтернатива (расширить матрицу
  прямо в фазе) отклоняется: канон правит P0 (D5).

---

## §K. Что фазой НЕ делается (границы, зафиксированные каноном)

1. **FSM-01 `enrollment`** — ребро `activate` реализовано фазой P2 (item P2.5); фазы заявки
   (`request`/`register`/`take_in_review`/`approve`/`reject`/`cancel`) и `pub_enrollment_requests` —
   фаза **P10** (D27).
2. **FSM-06 `club`** и весь домен `org_club*` — фаза **P7**; фаза P6 только публикует события,
   на которые P7 подписывается.
3. **FSM-21 `sanctions`**, `mod_sanctions`, `mod_appeals`, ModKit/`PrescreenGate` — фаза **P10**.
4. **FSM-03 `course`**, `mkt_*` — фаза **P13**.
5. **`gov_school_contingent_snapshots`** (потребитель `entry_basis`/`exit_basis`) — фаза **P13**.
6. **Эпизод отсутствия по справке (F-38)** — носитель проектирует P0.7, реализует журнальная фаза
   (P4/P5-долг D46), НЕ P6; не путать с `idt_enrollment_leaves`.
7. **Рассылка `ntf_`** — домен уведомлений реализован фазой P5; P6 публикует события и дописывает
   строки реестра маршрутизации, собственных драйверов не заводит.
8. **Файловое хранилище** — `Files\Contracts` (P5); P6 регистрирует морф-цели в `AttachableRegistry`.
9. **Правка канона** (DP-12 §3 deletion-test, §3.17 значения статусов, карта модулей, каталог §4) —
   фазы P0; расхождения фиксируются как гейты и эскалации, не чинятся кодом (D5).
