---
type: findings
plan: 2026.08.06-EDUFY-BUILD
created: 2026-08-06
layer: 1
phase: P2
method: READ-ONLY разведка субагентом (general-purpose), 2026-08-06, без правок канона
sources:
  - plans/EDUFY-2/root/10_design/domains/DP-01_identity-settings.md
  - plans/EDUFY-2/root/10_design/domains/DP-09_multi-school-identity.md
  - plans/EDUFY-2/root/10_design/domains/DP-12_transitions-data.md
  - plans/EDUFY-2/root/10_design/processes/FSM-01_student-enrollment.md
  - plans/EDUFY-2/root/10_design/processes/FSM-08_academic-leave.md
  - plans/EDUFY-2/root/10_design/processes/00_FSM_PATTERN.md
  - plans/EDUFY-2/root/10_design/19_MODULE_MAP.md
  - plans/EDUFY-2/root/10_design/04_ACCESS_MODEL.md
  - plans/EDUFY-2/root/10_design/adr/ADR-mega-portal-architecture.md
  - plans/EDUFY-2/root/delta-schema-v2.md §1.1 №11–13, §1.2 №20/№22, §3.1
  - plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md
---

# P2 — разведка канона W1 + WD-1 (identity, орг-структура, двухзерновые членства, согласия, tenancy)

> Слой 1 (сырьё). Отчёт READ-ONLY-разведки, снятый в дизайн-заходе 2026-08-06 ДО детализации
> фазы P2. Все пути — относительно `plans/EDUFY-2/root/` (после исполнения P0.1 канон
> переезжает в `docs/03_Dev/design/**` — при чтении после P0.1 подставлять новый корень).
> Авторский синтез поверх этого отчёта — `research/05-p2-identity-and-membership.md`.

---

## 0. Рамка: состав W1 и WD-1

- `30_roadmap/01_IMPL_ROADMAP.md:111` — W1: «`set_` + `org_` (buildings/rooms/years/terms/calendar) …
  M0: резолвер `set_` (Must, DP-01/P2), **онбординг школы** (Must, DP-01), **членство FSM**
  (Must, DP-01 §2.1), **согласия append-only** (Must, DP-01)».
- `01_IMPL_ROADMAP.md:37` — WD-1: «двухзерновая модель членства:
  `idt_school_enrollments`/`idt_student_transfers`/`idt_enrollment_leaves` (№11–13 дельты),
  №20–22, координаторы выбытия/внутришкольного перевода, верификация учителя
  (`idt_staff_verifications`, FSM-20); инв. 74–79, 91–96; FSM-01/02/04/05/07/08/09/10»; фаза Ф1.
- `01_IMPL_ROADMAP.md:47` + `adr/ADR-mega-portal-architecture.md:199-201` — «Инвариант-тесты
  74–102 (enforcement-реестр §5 БД-спеки P6) — **первый слой W1 потомка** (D10)»; «оба «нулевых»
  слоя (инвариант-тесты + enforcement границ) предшествуют фичам»; «Гейт D3/D13: реализация не
  стартует до стабилизации схемы (P6) и финализации провизорных enum».

## A. FSM-01 — зачисление ученика (`enrollment`)

**Носители состояния** (§1, стр. 30-34): «процессные фазы — `pub_enrollment_requests.status`
(заявка; канон §3.7); результат — строка `idt_school_enrollments` (delta-schema §1.1 №11).
Машина одна: состояние процесса живёт на заявке, членство — результат Action, не вторая машина
(у членства свой статусный жизненный цикл, им владеют FSM-04/08)».

**Границы** (§1, стр. 21-28): приход с оформленным ПЕРЕВОДОМ — FSM-02, «здесь
`entry_basis ∈ {initial, re_enrollment}`»; смена класса после зачисления — FSM-05; выбытие —
FSM-04; академразрыв — FSM-08.

### A.1 Состояния (§3, стр. 54-61)

| State | Носитель | Терминал |
|:--|:--|:--|
| `requested` | `pub_enrollment_requests.status=new` | нет |
| `in_review` | `pub_enrollment_requests.status=contacted` | нет |
| `approved` | **носителя нет → Delta-candidate №1** («решение принято, членство ещё не активно — приём в 1-й класс весной при зачислении к 1 сентября») | нет |
| `enrolled` | `pub_enrollment_requests.status=enrolled` + `idt_school_enrollments(status=active)` | да |
| `rejected` | `pub_enrollment_requests.status=rejected` | да |
| `cancelled` | **носителя нет → Delta-candidate №2** | да |

### A.2 Рёбра (§4, стр. 81-89)

| Ребро | from → to | Guard (только subject) | Policy (актор) | Action |
|:--|:--|:--|:--|:--|
| `enrollment.request` | `[*]` → `requested` | обязательные поля заявки (`parent_name`, `phone`); сайт школы опубликован (`pub_sites.is_published`) | аноним/родитель с витрины | создать `pub_enrollment_requests`; `ntf_` `category=enrollment` админам школы |
| `enrollment.register` | `[*]` → `requested` | обязательные поля заявки | школьный админ/секретарь | создать `pub_enrollment_requests` (личная явка, тот же носитель); `ntf_` НЕ рассылается |
| `enrollment.take_in_review` | `requested` → `in_review` | — | школьный админ/секретарь | `processed_by` = взявший в работу |
| `enrollment.approve` | `in_review` → `approved` | `child_grade` задан | школьный админ/секретарь | зафиксировать `entry_order_ref`; `ntf_` заявителю, если у него есть аккаунт |
| **`enrollment.activate`** | `approved` → `enrolled` | см. A.3 | школьный админ/секретарь | см. A.3 |
| `enrollment.reject` | `requested \| in_review` → `rejected` | — | школьный админ/секретарь | причина — `comment`/audit_log; `ntf_` заявителю |
| `enrollment.cancel` | `requested \| in_review \| approved` → `cancelled` | — | заявитель/родитель; админ по обращению семьи | `ntf_` админам школы |

### A.3 Ребро `activate` — предусловия и постусловия (§4, стр. 87)

**Guard (три условия, без актора):** (а) аккаунт ребёнка `users` существует **и связан с
заявкой**; (б) НЕТ строки `idt_school_enrollments(student_id, school_id)` со
`status ∈ {active, academic_leave}` — **инв. 92**; (в) для очной формы определён класс приёма.

**Action:** создать `idt_school_enrollments(status=active, education_form,
entry_basis=initial|re_enrollment, entry_order_ref, enrolled_at)`; для очной формы — класс-строку
`idt_student_enrollments` (**инв. 91**); заявка → `enrolled`; «онбординг-механизмы школы
(создание/линковка `idt_parent_links`, сбор консентов — DP-01, **вне FSM**, инициируются здесь)»;
`ntf_` `category=enrollment` родителю.

**Детерминация `entry_basis`** (§4, стр. 91-95): «Guard-независимая детерминация в Action
`activate`: `re_enrollment`, если существует закрытая строка `idt_school_enrollments` той же пары
(student, school); иначе `initial` (инв. 92: close+open, реанимация закрытой строки запрещена).
`transfer_in` этим процессом НЕ ставится никогда — это FSM-02 (`transfer.accept`)».

### A.4 Акторы (§2, стр. 45-50)

Родитель/заявитель — «аккаунт `users` **не обязателен на фазе заявки** (лид: `parent_name`/`phone`)»,
подаёт `request`, отзывает `cancel`. Школьный админ/секретарь (`idt_school_staff` школы) —
`register`, `take_in_review`, `approve`, `reject`, `activate`. Директор — «утверждает решение
(приказ), платформа фиксирует `entry_order_ref`, цепочка подписания вне FSM», **собственных рёбер
нет**. Платформенный админ — «штатных рёбер не двигает».

### A.5 Edge-cases (§5, стр. 99-145)

1. Multi-school: Guard `activate` скоуплен парой (student, **school**); «членства других школ не
   проверяются и не блокируют (инв. 74… инв. 75/92: единственность активного — per school)».
2. Зачисление посреди года — `enrolled_at` любой датой (инв. 23).
5. Семейное/самообразование/экстернат — `activate` с `education_form ∈ {family, self_education}`
   создаёт школьную строку **БЕЗ класс-строки** (Guard (в) — только для очной формы).
6. Дубль заявки — «структурной дедупликации нет (лид не несёт `user_id`); школа закрывает лишнюю
   `enrollment.cancel`. Инв. 92 страхует от двойной активации».
7. Будущая дата: заявка живёт в `approved`, `activate` исполняется по наступлении даты; «кем —
   админ вручную или школьный batch-job — **детально решают планы-потомки**». Обоснование
   обязательности `approved`: «активная школьная строка с будущим `enrolled_at` подделывала бы
   текущий контингент».
8. Одномоментное оформление при явке — «последовательный fire `register → take_in_review →
   approve → activate` одной сессией UI. **Shortcut-ребро `[*] → enrolled` НЕ вводится**».
9. Передумали ПОСЛЕ `activate` — это выбытие (FSM-04, `exit_basis=parent_decision`).

### A.6 Delta-candidates FSM-01 (§7, стр. 164-169) — 4, все additive

1. `pub_enrollment_requests.status` +`approved`; 2. +`cancelled`; 3. `enrollment_id? →
idt_school_enrollments` («аудит-связь лид → членство»); 4. `student_user_id? → users` — «Guard (а)
ребра `activate` **сейчас опирается на связь, живущую вне схемы**».

### A.7 AC (§8)

AC-1 happy-path; AC-2 multi-school (создаётся ВТОРАЯ активная школьная строка); AC-3 отказ Guard
при `status=academic_leave` («с машинной причиной»); AC-4 отказ Policy (админ школы A на заявке
школы B, «попытка — в audit_log»); AC-5 re-enrollment.

## B. FSM-08 — академический отпуск (`leave`)

**Композиция двух машин** (§1, стр. 18-22, 35-41): **A** — `idt_school_enrollments.status`
(`active ↔ academic_leave`), «этот FSM владеет **только рёбрами ГРАНИ отпуска**, не всей
топологией школьного статуса»; **B** — `idt_enrollment_leaves` (эпизоды, append-only), состояния
`open` (без `ended_at`) / `closed`.

| Ребро | Машина, from → to | Guard | Policy | Action |
|:--|:--|:--|:--|:--|
| `leave.grant` | A: `active` → `academic_leave` | НЕТ открытого эпизода на членстве | школьный админ/секретарь | **закрыть активные класс-строки школы** (`left_reason=academic_leave`, инв. 93); файр `leave.open_episode` **той же транзакцией**; `ntf_` родителю |
| `leave.open_episode` | B: `[*]` → `open` | — (только из Action `grant`) | тот же вызов | создать `idt_enrollment_leaves(starts_at, planned_until?, reason?, created_by)` |
| `leave.extend` | B: `open` → `open` | `ended_at IS NULL` | школьный админ/секретарь | `UPDATE planned_until` + `audit_log` — «история продления — в audit_log, **не новая строка**» |
| `leave.return` | A: `academic_leave` → `active` | для очной формы — класс приёма определён | школьный админ/секретарь | файр `leave.close_episode` той же транзакцией; **открыть НОВУЮ класс-строку** (инв. 9 — класс мог смениться); `ntf_` |
| `leave.close_episode` | B: `open` → `closed` | — (только из Action `return`) | тот же вызов | `ended_at`; «досрочный/штатный — различие только по дате, не топологическое» |

Несущее: **школьная строка НЕ закрывается** (контингент сохранён, инв. 93); класс-строки
закрываются с `left_reason=academic_leave` («ученик в отпуске не состоит в ростере и не копит
пропуски», DP-12 §4.1 TR-3); повторный `leave.grant` создаёт НОВУЮ строку эпизода (append-only);
выход из отпуска в перевод/выбытие — чужие FSM, но закрытие открытого эпизода перечислено явно в
Action `transfer.complete` (FSM-02) и `expulsion.finalize` (FSM-04) — иначе «открытый эпизод
«переживёт» закрытую школьную строку»; бессрочный отпуск легален (`planned_until` nullable);
`leave.grant` школы A не трогает членство школы B; §6 — новых enum-значений не требуется.

## C. Паттерн FSM (`00_FSM_PATTERN.md`)

**Четыре слоя** (§1, стр. 35-40): Topology (только состояние) · Guard (только subject/payload,
**БЕЗ actor**) · Policy (actor + subject) · Action (subject + payload).

**Инварианты слоёв** (§1, стр. 42-57), «нарушение = дефект спеки»:
1. **Guard не знает про актора** — «слова «админ», «родитель», «модератор», «директор» в
   Guard-колонке **запрещены**»; легально «у автора листинга `status=verified`» (атрибут subject).
2. **Policy не дублирует топологию и Guard.**
3. **Action — единственное место побочных эффектов** (создание строк, close+open членств, `ntf_`,
   `audit_log`); «смена состояния subject НЕ перечисляется».
4. **Один путь записи** — «любая смена статуса-носителя через ребро; **прямой `UPDATE status`
   вне машины запрещён** (реализационный **grep-контракт**, инвариант спеки для планов-потомков)».

**Именование** (§2): `<process>.<verb>`, snake_case-глагол, уникальность в пределах процесса;
кросс-процессные ссылки — **по именам рёбер**, не по парам состояний; `reject ≠ cancel ≠
withdraw`; «системные/джобовые рёбра именуются так же — «system» это **Policy**»; `from` списком
= одно ребро.

**Запрещено:** прямой `UPDATE status`; акторы в Guard; **shortcut-рёбра под UI** (§6);
вложенные/иерархические FSM и «новые абстракции сверх четырёх слоёв» (§5); ребро, двигающее обе
машины сразу — «синхронизация ТОЛЬКО через Action, атомарно в одной транзакции» (§5); «молча
выкинуть состояние/ребро «потому что в схеме нет поля»» (§4); «перенесём заодно» вопреки матрице
DP-12 §2.3 (инв. 94); «процесс ломает identity-модель → СТОП, эскалация» (§4).
Дисциплина данных (§4): каждое состояние имеет носителя `таблица.поле=значение` либо строку в
Delta-candidates; «где-то в схеме» не принимается. Нумерация инвариантов — «**ТОЛЬКО по
`delta-schema-v2.md` §2**, D13» (§6, стр. 156).

## D. DP-01 — identity, членства, согласия, `set_`

### D.1 Персона/аккаунт/членство

Один `users`-аккаунт; **роль порождается членством**. Родитель — не роль AzGuard: «это членство
`idt_parent_links`, проверяемое доменным кодом напрямую» (§1 сц.6). «Учитель = родитель в той же
школе» — обе «шляпы» доступны одновременно без переключателя. Совместитель:
`unique(user_id, school_id)` на `idt_school_staff` «разрешает ровно это» (§1 сц.12).
**Слияние дублей** — D-C (§3, стр. 117): `users.merged_into_id? → users (self, nullOnDelete)` +
`merged_at ts?`, **read-time redirect**, не write-time перезапись FK; инв. 12 — ровно один уровень
косвенности, цепочки `A→B→C` запрещены, «доменный код **обязан резолвить** эффективный `user_id`
при чтении».
**FSM класс-членства** (§2.1, стр. 46-60): `[*] → Active` (INSERT); `Active → Left` (UPDATE той же
строки: `left_at`, `is_active=false`); **`Left → Active` (UPDATE той же строки, `left_at=NULL`) —
«повторное зачисление в ТОТ ЖЕ класс, тот же год — `unique(student_id, class_id)` требует reuse
строки, не INSERT»**. Инв. 9: «переход между РАЗНЫМИ `class_id` — ВСЕГДА close+open, никогда
`UPDATE class_id`» (иначе исторические `jrn_*` «переехали» бы вместе с учеником).

### D.2 Консенты

Типы: as-is платформенные — `pd_processing`, `voice_processing`, `camera_*`, `marketing`;
v2 school-scoped — `messaging`, `social_participation`, `media_publication`,
`ai_behavior_analysis`, `ai_parent_summary`; плюс `marketplace_live_participation` (платформенный,
`school_id=NULL`).
**Append-only** (§2.2, стр. 62-77): `NotGranted → Granted (INSERT granted=true, policy_version=vN,
seq++)`; `Granted → Revoked (INSERT granted=false, seq++)`; `Revoked → Granted`; `Granted →
Granted` (ре-акцепт новой версии политики).
**Чтение «текущего»:** «`ORDER BY granted_at DESC, seq DESC LIMIT 1` в рамках ключа группировки».
**Группировка:** `(student_id, type, school_id)` для school-scoped; `(student_id, type)` при
`school_id IS NULL` для платформенных.
**Легаси-ловушка** (§1 сц.7): «миграция `idt_consents` имеет ОДНОВРЕМЕННО поле `revoked_at` И
комментарий «отзыв = новая строка». Два конкурирующих паттерна ревокации сосуществуют в схеме».
Инв. 10: `revoked_at` — легаси, «не читается и не пишется новым кодом».

### D.3 Онбординг школы и `child_account_creation_mode`

Развилка (§1 сц.2): «админ школы создаёт `users`+`idt_student_enrollments` пакетно (импорт) ИЛИ
рассылает приглашение → родитель сам регистрирует `users`(student) + `idt_parent_links`. Обе ветки
допустимы схемой, но **какая дефолтная — не зафиксировано нигде**». Закрытие — настройкой (§4.2):
`idt.child_account_creation_mode`, enum(`admin_only`/`parent_self_service`/`hybrid`), дефолт
**`hybrid`**, уровень **school**. Ещё два ключа периметра: `idt.enrollment_auto_close_on_archive`
bool=**true**, school — «сервис расформирования класса **обязан прогнать резолвер этой настройки,
не голый `UPDATE is_active`**»; `idt.staff_termination_unassigns_subjects` bool=**false**, school.

### D.4 Резолвер `set_` (§2.3)

Порядок `user → class → school → platform default`; шаг пропускается, если уровень не входит в
`scope_levels` ключа; останов на самом специфичном найденном override. Ограничение (§1 сц.5):
«`set_values.uuidMorphs(scope)` **не поддерживает композитный скоуп «user в контексте конкретной
школы»**» — YAGNI, зафиксировано на будущее. Инв. 11: инв. 8 применяется **только** к ключам с
`constraints.platform_minimum`.

### D.5 Возрастные пороги — **чисел в каноне нет**

DP-01 §5.3: «Возрастные пороги самостоятельного управления `idt_consents` — подтверждено
технически: append-only модель + `granted_at`/`seq` поддерживает переключение «кто может писать
строку» (родитель → сам несовершеннолетний по достижении порога) **БЕЗ изменения схемы** —
реализационная деталь авторизации записи, **не блокирует W1**. Юридический порог сам по себе не
решается здесь».
DP-01 §5.2: `idt_consents` группируется по `(student_id, type)`, «не различая, какой из родителей
дал последнее согласие/отзыв»; «последний действующий родитель «перекрывает» решение другого,
`is_primary` на это не влияет» — вопрос юристу.
`04_ACCESS_MODEL.md` §4: «Возрастные пороги … **не решаются здесь**, пакетный вопрос юристу».
Единственное число во всём наборе — **13+ как research-факт чужой платформы** (Remind), не норма
Edufy; носитель будущего порога — `msg_policies.min_target_age` + `msg.teacher_student_dm_min_age_years`
(**мессенджерная ось, к консентам отношения не имеет**).

## E. DP-09 — multi-school identity

**Вердикт по паттерну** (§2): «**Отдельный person-слой (паттерн `account→N users`) — НЕ вводится.
`users` + членства (`idt_student_enrollments` / `idt_school_staff` / `idt_parent_links` /
`tut_registrations`) + AzGuard per-school контекст — достаточно**»; найденные дыры — «дефекты
денормализации/уникальности на ПЕРИФЕРИИ, не дефект ядра identity».

**Инв. 74** (§4.1, дословно): «У пользователя одновременно может быть N активных членств…
Доменный код **НИГДЕ не вправе резолвить «школу пользователя» как единственную** — школьный
контекст всегда приходит извне (AzGuard `AuthorizationContext(contextType='school')` из
маршрута/сессии, `ai_tasks.school_id` из задачи), **никогда не выводится «первым активным
членством»**». «Единственная точка «схлопывания» N контекстов — UI/уведомления (переключение
активного школьного контекста) — **состояние сессии, НЕ схема**» (§1 сц.10).

**Инв. 75:** «Не более одного активного `idt_student_enrollments` на `(student_id, school_id)`…
Активные enrollments в РАЗНЫХ школах не ограничены — включая переходный период перевода (донор +
приёмник одновременно). **Проверка — сервис зачисления до INSERT** по денорм `school_id` (D-B)».
**Инв. 76:** `idt_student_profiles.school_id`/`region_id`/`grade` — легаси-денорм; «новый код не
использует эти поля для скоупинга, авторизации, биллинг-атрибуции и гос-отчётности»; «Сегмент
«B2C vs школьник» выводится из **наличия активных enrollments**, не из `school_id IS NULL`».
**Инв. 77:** `idt_knowledge_map` и поведенческий профиль — **person-level**, «единые на человека
через все школьные и B2C-контексты; per-school копий не существует»; обновление из school-scoped
источника — только при действующем `idt_consents(ai_behavior_analysis, school_id=A)`; кросс-школьно
доступен только person-level агрегат.
Прочее: инв. 78 (платящий контекст `ai_tasks` — ровно один); инв. 79 (`jrn_parent_digest` —
функциональный unique `(parent_id, student_id, COALESCE(school_id,''))`, волна W9). Новых
`set_`-ключей 0; per-school mute уведомлений — явный YAGNI (`ntf_preferences (user_id, category,
channel)` **не school-scoped**). `idt_parent_links` — граф person↔person **без school-скоупа**
(OneRoster `relationships`), дельты не требует.

## F. DP-12 — переходы

### F.1 Двухзерновая модель (§0, §4.1)

Класс-зерно не может быть носителем школьных фактов: «отчислен из школы»/«выпущен»/«переведён»
неотличимы от перехода в соседний класс; академразрыв выражается «дырой»; основание/приказ —
атрибут школьного события; непрерывность «на класс-зерне рвётся каждый учебный год»; форма
обучения — свойство отношения «ученик↔школа». Вердикт: вводится `idt_school_enrollments` (D-1);
класс-зерно **не переписывается** (additive `left_reason`, D-4); «инв. 9 и вся история `jrn_*`
неприкосновенны. **Event-sourcing НЕ вводится**».
**TR-1 (канон 91):** «Активная строка `idt_student_enrollments` школы X **требует** активной строки
`idt_school_enrollments` той же школы со `status=active`; **проверка — сервис зачисления до
INSERT**. School-зерновые факты (статус контингента, форма обучения, основания, отпуска) живут
ТОЛЬКО на школьной строке».
**TR-2 (92):** close+open; «повторное зачисление — НОВАЯ строка (`entry_basis=re_enrollment`),
**реанимация закрытой запрещена**. Не более одной строки со `status ∈ {active, academic_leave}`
per `(student_id, school_id)` — **сервис** до INSERT (**DB-unique не ставится — запретил бы
re-enrollment**)». ⚠ См. §I п.8 — вердикт P6.3/D12 (partial unique) это уточняет.
**TR-3 (93)** — см. B. **TR-4 (94)** — перевод управляет только будущим. **TR-5 (95)** —
координатор ≠ членство; «переход transfer-строки в `completed` **обязан ссылаться** на закрытую
донорскую (`from_enrollment_id`) и открытую приёмную (`to_enrollment_id`)»; «двойное активное
членство донор+приёмник до `completed` — легальное переходное состояние». **TR-6 (96)** —
«непрерывность — вывод, не флаг»; «летний rollover закрывает только класс-строки
(`left_reason=year_end`) и НЕ трогает `idt_school_enrollments`».
Статусная модель школьной строки (§2.1): `active` / `academic_leave` / `left` (терминально);
«смена учебного года, класса, формы обучения статуса НЕ меняют: форма — `education_form` (UPDATE +
audit_log, **history-таблица не заводится**)».

### F.2 Матрица судеб §2.3 (кросс-школьный перевод A→B)

| Сущность | Судьба |
|:--|:--|
| `idt_school_enrollments` | A: close (`status=left`, `exit_basis=transfer`); B: open (`entry_basis=transfer_in`); перекрытие активных допустимо |
| `idt_student_enrollments` | A: close (`left_reason=school_transfer`); B: open |
| `org_club_members` | школьные секции A: close **шагом процесса** (не автокаскадом); внешкольные (`school_id NULL`) — не затрагиваются |
| `idt_consents` school-scoped | **НЕ переезжают и НЕ отзываются**; «школа B собирает СВОИ согласия с нуля» |
| `idt_student_profiles` / `idt_knowledge_map` | ничего не делается (person-level) |
| `jrn_*` | «История школы A неприкосновенна — не переезжает, не правится, не пересчитывается» |
| `msg_`/`soc_`-членства | беседы/членства A остаются историей; членство закрывается, НЕ удаляется |
| `jrn_parent_digest` | строка (parent, student, A) перестаёт обновляться; строка B создаётся сервисным триггером |
| B2C-контур, `bil_` школ, `ntf_preferences` | не затрагиваются |
| `ai_sessions`/`ai_tasks` A | история остаётся школе A |
| `gov_`-витрины / `audit_log` | движение попадает в снапшоты обеих школ / операции фиксируются |

Общий принцип: «единственные активные действия процесса — **close членств донора + open членств
приёмника**; всё остальное — «бездействие по правилу», и оно **нормативно**»; «сущность вне
матрицы по умолчанию НЕ затрагивается».

### F.3 Координаторы

`idt_student_transfers` (№12) — «носитель СОСТОЯНИЯ процесса перевода, **не членства** (TR-5)»;
обе стороны nullable — покрывает приход извне платформы и уход «в никуда».
`idt_enrollment_leaves` (№13) — эпизоды отпуска, append-only.

### F.4 Границы волны

Внутри WD-1 (Ф1): FSM-01, FSM-02, FSM-04, FSM-05, FSM-07, FSM-08, FSM-09, FSM-10, FSM-20.
**Выводится, структур НЕ заводится:** повторный год (по grade), непрерывность (TR-6), «смена
города» (частный случай перевода/смены формы), таблица «приказов» (достаточно `*_order_ref`),
event-log переходов. **Вне DP-12:** модерация учителя и апелляции (`mod_appeals` — «известная
дыра»), маркетплейс (Ф3), секции (Ф2). Семейное/экстернат «готово структурно; аттестационная
механика — P3 + **юр-сверка**»; `EducationForm` помечен `[UNVERIFIED]` по 273-ФЗ.

### F.5 Провизорные enum'ы (§4.3; канон-реестр — `delta-schema-v2.md` §5)

`SchoolEnrollmentStatus` (active/academic_leave/left) · `EducationForm`
(full_time/part_time/distance/family/self_education) · `EnrollmentEntryBasis`
(initial/transfer_in/re_enrollment) · `EnrollmentExitBasis` (transfer/graduation/parent_decision/
family_education/unknown/other + `school_decision`) · `StudentTransferStatus` (draft/pending_donor/
pending_recipient/approved/completed/cancelled) · `ClassEnrollmentLeftReason` (year_end/
class_transfer/school_transfer/academic_leave/withdrawal/attestation_end + `graduation`/`form_change`).
Гейт D3/D13: «реализация не стартует до финализации провизорных enum» (статусы финализации —
БД-спека §4 «Реестр финализации», все перечисленные — **финал**).

### F.6 Точные DDL-строки WD-1 (`delta-schema-v2.md` §1.1 №11–13, §1.2 №20/№22)

- **№11 `idt_school_enrollments`:** `student_id → users · school_id → org_schools · status str(20)=active ·
  education_form str(20)=full_time · entry_basis str(30)=initial · entry_order_ref str(100)? ·
  enrolled_at date · exit_basis str(30)? · exit_order_ref str(100)? · left_at date? · is_active
  bool=true · ts` · `index(student_id, is_active)` · `index(school_id, status)`; «**БЕЗ
  `unique(student_id, school_id)`** — повторное зачисление = новая строка».
- **№12 `idt_student_transfers`:** `student_id → users · from_school_id? / to_school_id? →
  org_schools · from_enrollment_id? / to_enrollment_id? → idt_school_enrollments · status
  str(30)=draft · initiated_by → users · reason str(200)? · requested_at ts · completed_at ts? ·
  ts` · `index(student_id)` · `index(from_school_id, status)` · `index(to_school_id, status)`
  (+ P3-дельты `agreed_exit_date`/`exit_order_ref`/`resolution_note`).
- **№13 `idt_enrollment_leaves`:** `enrollment_id → idt_school_enrollments · starts_at date ·
  planned_until date? · ended_at date? · reason str(150)? · created_by → users · ts` ·
  `index(enrollment_id)`.
- **№22:** `idt_student_enrollments +left_reason str(30)?`; **№20:** `idt_student_profiles` —
  deprecated-направление `school_id`/`region_id`/`grade`, **без DDL**.
- §4 п.7: «паттерн «единственность активного — сервис, без DB-unique» повторён в инв. 75/85/92 …
  **риск гонок вынесен в pre-mortem (кластер К-3 → митигация М-3, адресат P6)**».

## G. Модульная карта — владение и PSR-4

Правило (§0): «Владение таблицами — по префиксам с явными пере-приписками на уровне таблиц…
**Писать в таблицу может ТОЛЬКО модуль-владелец**».

| Модуль | Владение (W1/WD-1) | Зависит от (Contracts) |
|:--|:--|:--|
| `Platform` | `set_*`, `audit_logs`; резолвер `set_`, конвенции событий/шины, FSM-адаптер | — |
| `Identity` | `users`, `idt_student_profiles`, `idt_parent_links`, `idt_consents`, merge-структуры; RBAC-инфраструктура | Platform |
| `SchoolOrg` | `org_*` **ядро; ИСКЛЮЧЕНИЯ:** `org_club*` → Clubs; `org_ministries`, `org_school_ministry_history` → Government | Platform, Identity |
| `Contingent` | `idt_school_staff`, `idt_student_enrollments`, **`idt_school_enrollments`, `idt_student_transfers`, `idt_enrollment_leaves`**, `idt_staff_verifications`; переводы/академразрывы (FSM-01..FSM-10), верификация учителя (FSM-20) | Platform, Identity, SchoolOrg |
| `Showcase` | **`pub_*`** (в т.ч. `pub_enrollment_requests`, `pub_sites`) | Platform, Identity, SchoolOrg, Social, Files |
| `Analytics` | `jrn_parent_digest` | … |

**События зачисления:** явной таблицы «событие → владелец» в карте нет; норма §3.1 п.3:
«**Восходящие связи — событиями.** Координатор процесса публикует доменные события шагов;
домены-подписчики исполняют СВОИ судьбы по матрице DP-12 §2.3 идемпотентными обработчиками. Это
явный смоделированный шаг процесса, **не ретроактивный автокаскад**». §4: DP-01 → «identity-ядро/
согласия — Identity; **членства/онбординг-процессы — Contingent**; `set_`-резолвер — Platform».
Итог: **эмитент событий зачисления/движения — `Contingent`**.
Стыки (§3.1): только `Contracts` («импорт внутренних классов чужого модуля ЗАПРЕЩЁН»); «чужие
таблицы неприкосновенны… FK на уровне БД между модулями допустимы, но **FK ≠ право доступа из
кода**»; DAG «только влево»; enforcement с первого дня.
PSR-4 (ADR §Decision п.2 в редакции D18): папка `Modules/<Name>/`, namespace-корень — **голое
`<Name>\`**; слои `Domain/Application/Infrastructure/Presentation` + `Contracts`; «вертикальные
слайсы — точечно, только в процессных модулях (**Contingent**, Marketplace, Moderation)»;
регистрация — сервис-провайдер модуля.
Обоснование разделения Identity/Contingent (§7.1): «разные скорости изменения и разные
регуляторные плоскости (контингент/отчётность vs ПДн). **Критерий отката:** если 80% сценариев
Contingent сводятся к CRUD членств без FSM — слить обратно, Contracts не меняются».

## H. Мультитенантность и роли

- `02_DATA_MODEL.md:36-37`: «Tenancy: `school_id` на каждой школьной таблице (денормализация
  допустима ради скоупинга и индексов); **`school_id NULL` = B2C-контур без школы**».
- `02_DATA_MODEL.md:514` (инв. 7): «Все школьные таблицы фильтруются по `school_id` **на уровне
  query-скоупа**».
- Следствия W1: `idt_student_enrollments +school_id?` (DP-01 D-B), `idt_consents +school_id?`
  (D-A) — обе nullable additive.
- `school_id NULL` в ТРЁХ разных ролях, смешивать нельзя: (1) B2C-контур; (2) платформенный seed
  (`msg_policies`, `jrn_grade_scales`); (3) внешкольная сущность (`org_clubs`).
- Скоупинг доступа (`04_ACCESS_MODEL.md` §2): «per-school скоупинг — через `azguard/context`:
  `AuthorizationContext(panelId='app', contextType='school', contextId=school_id)`. Роли
  назначаются **контекстно (per school)** через `ContextualRoleGrantSource`… Резолвер контекста —
  `WorkspaceContextResolver`-аналог, извлекающий активную школу из маршрута/сессии».
- Роли (§1): роль порождается членством; «**`users.role` остаётся только платформенным дефолтом
  для аккаунтов без активных членств**». Ученик ← `idt_student_enrollments`; Родитель ←
  `idt_parent_links`; Учитель ← `idt_school_staff` + `idt_class_subjects`; Классрук — overlay
  `org_classes.homeroom_staff_id` (entity-scoped роль `HomeroomTeacherRole` через
  `HasScopedRoles`, «явный audit-trail, не implicit-флаг»); Админ/Директор/Методист ←
  `idt_school_staff.position`; Платформенный админ — глобальная роль, **не членство**, панель
  `admin`, **не wildcard**; AI-агент — `ai_agents`, изоляция per-задача.
- Платформенный минимум (§0): «Ни одна ступень конфигурации не может ослабить платформенный
  минимум — только сузить дальше»; школа может **ужесточать**, не ослаблять.
- Permission-формат `{panel}.{resource}.{action}`; «роли не хранятся в БД (код, версионируется в
  PR)»; runtime-grant для базовых ролей не используется.

## I. Расхождения и пробелы канона (найдено разведкой)

1. **Ловушка нумерации инвариантов.** DP-тексты несут ИСТОРИЧЕСКИЕ локальные номера, канон —
   только `delta-schema-v2.md` §2: DP-12 `TR-1..TR-6` = канон **91–96**; DP-11 «лок. 80–85» =
   канон **85–90**. FSM-01/FSM-08 уже ссылаются на канон-номера, DP-12 в тех же местах — на TR-*.
   Читая DP-12 напрямую, легко привязать тест к чужому инварианту.
2. **Конфликт «новая класс-строка при возврате» × `unique(student_id, class_id)`.** FSM-08
   `leave.return` и DP-12 TR-3 требуют **НОВУЮ** класс-строку; DP-01 §2.1 для того же класса того
   же года требует **reuse строки** (`Left → Active` UPDATE), т.к. `unique(student_id, class_id)`.
   Возврат из отпуска в тот же класс — ровно этот случай; INSERT упадёт на unique. **В каноне
   ветвление не задано.**
3. **Guard (а) ребра `activate` не имеет носителя в схеме** — признано самим FSM-01 (§7 №4);
   состояния `approved`/`cancelled` тоже (Delta-candidates 1-2). FSM-01 нереализуем целиком без
   4 delta-candidates на `pub_enrollment_requests`.
4. **Межмодульная граница на носителе FSM-01.** Состояние процесса живёт на
   `pub_enrollment_requests` (владелец — **Showcase**), а процесс принадлежит **Contingent**. При
   правиле «запись только владельцем» Contingent не вправе двигать машину. В карте коллизия
   **не разобрана**.
5. **`idt.child_account_creation_mode` не привязан ни к одному ребру** — DP-01 §4.2 закрывает
   развилку настройкой, FSM-01 её не упоминает («онбординг — вне FSM»). Где резолвится — **в
   каноне не задано**.
6. **Консент-гейта в зачислении нет.** DP-01 гейтит `pd_processing` «до первого AI-сеанса»; ни
   одно ребро FSM-01 не имеет Guard'а по консентам. Порядок «зачислили → собрали консенты»
   нормативно не закреплён.
7. **`04_ACCESS_MODEL.md` §1 старше школьного зерна** (создан 2026-07-07): порождающим членством
   ученика назван только `idt_student_enrollments`, тогда как канон — «семейство enrollment-строк
   обоих зёрен» (delta-schema §3.1). Матрица доступа под двухзерновую модель не переписывалась.
8. **Единственность активного членства нигде не защищена БД (в DP-текстах).** Инв. 75/92/85 —
   «сервис до INSERT», DP-12 TR-2 прямо пишет «DB-unique не ставится». Гонки признаны риском и
   делегированы P6 (кластер К-3 / М-3); `01_IMPL_ROADMAP.md:47` называет это «partial-unique
   вердикты единственности активного (D12)».
9. **Backfill `idt_school_enrollments` — спека была отложена** («отдельный раздел P6»); правило
   заполнения дано одной фразой DP-12 D-1 без решения по историческим строкам.
10. **Приоритет согласия между несколькими законными представителями не решён** (DP-01 §5.2) — при
    `hybrid`/`parent_self_service` и двух родителях это прямо касается онбординга W1.
11. **COI «учитель = родитель своего ученика»** (DP-01 §5.1) — «структурно ничего не блокирует»,
    guard не спроектирован; в FSM не отражён.
12. **`ntf_preferences` без school-скоупа** — зафиксированное ограничение: уведомления
    `category=enrollment` нельзя замьютить по конкретной школе.
13. **FSM-08 §10** содержит следы постфактум-исправлений («было ложное ✅ при дубле перехода»,
    «был рассинхрон: таблица приписывала переход `leave.return`») — индикатор, что чек-лист §7
    паттерна действительно ловит дефекты и его стоит прогонять на производных артефактах.
14. **`education_form` помечен `[UNVERIFIED]` по 273-ФЗ**, при этом `full_time` — дефолт колонки, а
    FSM-01 ветвится по «очной форме». Риск осознан и объявлен additive-безопасным.
</content>
</invoke>
