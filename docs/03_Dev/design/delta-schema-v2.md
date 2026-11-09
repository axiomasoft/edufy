---
tags: [edufy, design, delta-schema, consolidation]
created: 2026-07-11
updated: 2026-08-07
revised-by: 2026.08.06-EDUFY-BUILD P0.2 (§1.1 №5 — F-65); 2026.08.06-EDUFY-BUILD P0.7 (§1.4 №27–38 — F-36/F-37/F-38/F-40/F-41); 2026.08.06-EDUFY-BUILD P0.8 (§1.5 №39–46 — F-34/F-35/F-39/F-42/F-43/F-44/F-45/F-46)
status: draft
plan: EDUFY-2
item: P2.5
moved-from: plans/EDUFY-2/root/delta-schema-v2.md
---

# Delta Schema v2 — сводная дельта волны EDUFY-2 (фаза P2)

> Сводный документ P2.5. Авторинг: Fable 5, 2026-07-11. Компиляция дельт
> доменных проходов DP-09..DP-13 (`root/10_design/domains/`) в один документ —
> ЕДИНСТВЕННЫЙ вход транскрипции полной схемы для P6. Формат — дельта-таблица
> по образцу `02_DATA_MODEL.md` §2, каждая строка с DP-источником. Канон
> `02_DATA_MODEL.md` этим документом НЕ правится (роутинг §3 плана;
> консолидация — P6). Новых доменных решений здесь нет — только компиляция,
> сверка на конфликты и делегированные проходами консолидации (нумерация
> инвариантов, кросс-DP формулировки).

## 0. Правила чтения

- **Источники:** DP-09 (P2.1, multi-school identity) · DP-10 (P2.2,
  министерский контур) · DP-11 (P2.3, секции) · DP-12 (P2.4, переходы) ·
  DP-13 (P2.6, маркетплейс §K). Полные сценарные обоснования — в проходах;
  здесь у каждой строки — короткое «Зачем» со ссылкой на сценарий источника.
- **Всё additive** (конвенция §0 канона): 19 новых таблиц, 1 nullable-колонка
  на as-is таблице, 1 deprecated-пометка без DDL, 1 правка v2-дизайна
  нереализованной таблицы, 4 enum/морф/seed-дельты без DDL. As-is таблицы
  (`users`/`idt_*`/`crs_*`/`tut_*`/`bil_*`/`mod_*`) структурно не тронуты.
- **Сверка счётчиков** (Validation P2.5): DP-09 — 2 дельты, DP-10 — 4,
  DP-11 — 7, DP-12 — 4, DP-13 — 9 (6 таблиц §2 + A-1..A-3). Итого 26 строк
  в §1 (§1.1: 19, §1.2: 3, §1.3: 4) — счёт **волны EDUFY-2**.
- **Реестр продолжен ревизией канона** (план `2026.08.06-EDUFY-BUILD`): §1.4 —
  12 дельт `P0.7` (№27–38, контингент и аттестация); §1.5 — 8 дельт `P0.8`
  (№39–46, организация учебного процесса). Нумерация сквозная, счётчики волны
  EDUFY-2 выше не переписываются; итог реестра — **46 строк**.
- **Нотация** — §3 канона: `id uuid PK` по умолчанию, `?` = nullable,
  `→` = FK, `ts` = timestamps, string+PHP-enum, jsonb для гибких структур.
- **Новые префиксы волны:** `gov_` (гос-контур витрин/снапшотов, DP-10 —
  граница изоляции физическая, проверяемая grep-ом) · `mkt_` (маркетплейс
  авторов, DP-13). Секции — расширение `org_` (семейство `org_club*`,
  решение DP-11 §0.1: слово `section` в идентификаторах запрещено).

## 1. Сводная дельта-таблица

### 1.1 Новые таблицы (19)

| # | Таблица | Колонки / ключи | Зачем (сценарий) | Источник |
|:-:|:--|:--|:--|:--|
| 1 | `idt_ministry_staff` | `user_id → users · ministry_id → org_ministries · position str(100)? · appointed_at date? · revoked_at date? · is_active bool=true · ts` · `unique(user_id, ministry_id)` | Членство порождает роль чиновника (вердикт DP-09/ACCESS §1); `idt_school_staff` непригодна (`school_id NOT NULL`). Close, не delete | DP-10 D-1 (сц.1/9) |
| 2 | `org_school_ministry_history` | `school_id → org_schools · ministry_id → org_ministries · valid_from date · valid_to date? · reason str(100)? · created_by → users · ts` · `unique(school_id, valid_from)`; активная строка = `valid_to IS NULL` | Источник истины периодов подчинения (close+open, паттерн инв. 9); `org_schools.ministry_id` — денорм текущего (паттерн D-B) | DP-10 D-2 (сц.3) |
| 3 | `gov_ministry_school_stats_daily` | `ministry_id → org_ministries · school_id → org_schools · date date · attendance_rate decimal(5,4)? · avg_mark decimal(5,2)? · students_active_count int=0 · classes_count int=0 · staff_active_count int=0 · ts` · `unique(ministry_id, school_id, date)`; nightly job; источники — ТОЛЬКО school-scoped агрегаты школ юрисдикции на дату (по №2) | Дашборд чиновника (read-model §3.13); состав УЖЕ директорской витрины; `ministry_id` в строке = снапшот подчинения на дату | DP-10 D-3 (сц.1/4/6) |
| 4 | `gov_school_contingent_snapshots` | `school_id → org_schools · ministry_id? → org_ministries · academic_year_id → org_academic_years · snapshot_date date · students_total int · students_by_grade jsonb · admissions_count int=0 · withdrawals_count int=0 · graduates_count int=0 · staff_total int? · payload jsonb? · submitted_at ts? · ts` · `unique(school_id, snapshot_date)` | Регламентный годовой поток класса ОО-1 (RAG:✅ P1.3, приказ №483) — зафиксированный факт, не кэш; источник счётчиков движения — `idt_school_enrollments` (№8, кросс-связь §4.4); построчный маппинг граф — `[UNVERIFIED]` до бланка, детализация P6 | DP-10 D-4 (сц.8) |
| 5 | `org_clubs` | `school_id? → org_schools (NULL = внешкольная) · name str(150) · description text? · club_kind str(20) (sport/arts/science/tech/language/other) · sockit_group_ref str(40)? (public-id группы SocKit — соц-фасад секции; **строковая ссылка, НЕ FK**, F-65) · capacity smallint? · is_paid bool=false («на вырост») · is_active bool=true · ts` · `index(school_id)` | Носитель first-class секции (§A т.4); учебная сущность ≠ соц-фасад (DP-11 §0.2, две связанные сущности) | DP-11 D-1 (сц.1–10) |
| 6 | `org_club_staff` | `club_id → org_clubs · user_id → users · role str(15)=leader (leader/assistant) · started_at date? · ended_at date? · is_active bool=true · ts` · `index(club_id, is_active)` · `index(user_id)` | Право вести секцию порождается членством (канон ACCESS §1); внешний руководитель без `idt_school_staff` | DP-11 D-2 (сц.7) |
| 7 | `org_club_members` | `club_id → org_clubs · student_id → users · school_id? → org_schools (денорм club.school_id, инв. 7) · status str(15)=pending (pending/active/left/rejected/removed) · joined_at ts? · left_at ts? · is_active bool=true · created_by → users · ts` · `index(club_id, status)` · `index(student_id, is_active)` | Членство-история по канону инв. 9 (close+open; повторная запись = новая строка — БЕЗ `unique(club_id, student_id)`, единственность активного — инв. 85) | DP-11 D-3 (сц.1/3/8) |
| 8 | `org_club_schedules` | `club_id → org_clubs · weekday smallint (1–7) · starts_at time · ends_at time · room_id? → org_rooms (школьная) · place str? (внешкольная) · valid_from date · valid_to date? · is_active bool=true · ts` · `index(club_id, weekday)` | Собственная лёгкая сетка в абсолютном времени: reuse `sch_timetable_entries` доказанно несовместим (4 NOT NULL FK на класс/предмет/слот/школу) | DP-11 D-4 (сц.4/5) |
| 9 | `org_club_sessions` | `club_id → org_clubs · schedule_id? → org_club_schedules (NULL = точечное) · school_id? → org_schools (денорм) · date date · starts_at time · ends_at time · room_id? → org_rooms · topic str? · conducted_by? → users · status str(20)=planned (planned/held/cancelled) · notes text? · ts` · `unique(club_id, date, starts_at)` · `index(club_id, date)` | Занятие-факт по паттерну `jrn_class_sessions` (носитель посещаемости); термин — «занятие секции» (ClubSession), не «урок» | DP-11 D-5 (сц.4/6) |
| 10 | `org_club_attendance` | `session_id → org_club_sessions · student_id → users · status str(15) (present/absent/late/excused) · comment str? · marked_by → users · ts` · `unique(session_id, student_id)` | Посещаемость по паттерну `jrn_attendance` (reuse таблицы несовместим — класс-bound); отметка только человеком (паттерн инв. 1) | DP-11 D-6 (сц.6) |
| 11 | `idt_school_enrollments` | `student_id → users · school_id → org_schools · status str(20)=active (active/academic_leave/left) · education_form str(20)=full_time · entry_basis str(30)=initial · entry_order_ref str(100)? · enrolled_at date · exit_basis str(30)? · exit_order_ref str(100)? · left_at date? · is_active bool=true · ts` · `index(student_id, is_active)` · `index(school_id, status)`. БЕЗ `unique(student_id, school_id)` — повторное зачисление = новая строка; единственность активной — инв. 92. Backfill при вводе — см. §6 (риск, митигация М-2 pre-mortem) | Школьное зерно членства (§0 DP-12): статус контингента, основания приёма/выбытия, форма обучения, непрерывность для отчётности; класс-зерно эти факты не несёт. Провизорные enum'ы — §5. **Форма исправлена `P0.7`/F-41 — см. §1.4 №35:** `entry_order_ref`/`exit_order_ref` СНЯТЫ, введены `entry_order_id`/`exit_order_id → idt_enrollment_orders` | DP-12 D-1 (сц.1–5, 7–8, 10) |
| 12 | `idt_student_transfers` | `student_id → users · from_school_id? → org_schools (NULL = донор вне платформы) · to_school_id? → org_schools (NULL = уход вовне) · from_enrollment_id? → idt_school_enrollments · to_enrollment_id? → idt_school_enrollments · status str(30)=draft (провизорно, финализирует P3) · initiated_by → users · reason str(200)? · requested_at ts · completed_at ts? · ts` · `index(student_id)` · `index(from_school_id, status)` · `index(to_school_id, status)` | Координатор процесса перевода (состояние существует до/между enrollment-строками); первый носитель approval-под-паттерна; членств не порождает (инв. 95) | DP-12 D-2 (сц.1/10/12) |
| 13 | `idt_enrollment_leaves` | `enrollment_id → idt_school_enrollments · starts_at date · planned_until date? · ended_at date? · reason str(150)? · created_by → users · ts` · `index(enrollment_id)` | Эпизоды академразрыва append-only: второй отпуск не затирает историю первого; продление = UPDATE `planned_until` + audit_log | DP-12 D-3 (сц.4) |
| 14 | `mkt_author_profiles` | `user_id → users unique · status str(20)=draft (draft/pending_verification/verified/suspended/archived) · display_name str · bio text? · subjects jsonb? · verification jsonb? (состав — юр-пакет) · verified_by? → users · verified_at ts? · payout_details jsonb? (юр-схема — юр-пакет) · ts` | Автор-репетитор: платформенное членство-роль (канон DP-09); reuse `tut_registrations` отклонён (семантика покупателя, не поставщика) | DP-13 §2 (сц.1) |
| 15 | `mkt_listings` | `author_profile_id → mkt_author_profiles · course_id → crs_courses unique · kind str(15) (recorded/live/hybrid) · price decimal(14,2)? · currency char(3)=RUB · commission_rate decimal(6,4)? (override; NULL = платформенный конфиг; значения — seed/config вне волны, D9) · status str(15)=draft (draft/pending/published/hidden/withdrawn/removed) · age_from smallint? · age_to smallint? · published_at ts? · ts` · `index(status, published_at)` | Товарная обёртка курса: «учебный объект ≠ товар» (паттерн Stepik/Udemy, RAG:✅ P1.7); каталожная витрина — read-model поверх, не здесь | DP-13 §2 (сц.2/4/5/7/9) |
| 16 | `mkt_submissions` | `listing_id → mkt_listings · submitted_by → users · status str(20)=submitted (submitted/prescreen/in_review/changes_requested/approved/rejected/withdrawn) · ai_task_id? → ai_tasks (AI-пре-скрин, паттерн §3.5) · reviewed_by? → users · review_notes text? · resolved_at ts? · ts` · `index(listing_id, created_at)` · `index(status)` · частичный unique: `unique(listing_id) WHERE status IN ('submitted','prescreen','in_review','changes_requested')` | Заявка на публикацию — FSM-объект для P3; премодерация обязательна (safety-минимум детской площадки, инв. 100) | DP-13 §2 (сц.4) |
| 17 | `mkt_purchases` | `listing_id → mkt_listings · buyer_id → users (взрослый, инв. 98) · student_id → users (потребитель доступа) · payment_id? → bil_payments · amount decimal(14,2) · currency char(3)=RUB · commission_rate decimal(6,4) (фиксация ставки момента сделки; значение из конфига) · commission_amount decimal(14,2) · author_amount decimal(14,2) · sale_channel str(20)? (organic/author_link/…) · status str(15)=pending (pending/paid/refunded/revoked) · paid_at ts? · ts` · `index(buyer_id)` · `index(student_id)` · `index(listing_id, paid_at)` | Факт покупки: разведение buyer/student — следствие детской платформы; транзакционный слой — reuse `bil_invoices`/`bil_payments` без дельты | DP-13 §2 (сц.5/6/9) |
| 18 | `mkt_live_sessions` | `listing_id → mkt_listings · author_profile_id → mkt_author_profiles · title str? · starts_at ts · duration_minutes smallint? · external_meeting jsonb? (провайдер внешний) · recording_file_id? → att_files (retention — контур §3.8) · recording_required bool=true (инв. 101) · status str(15)=scheduled (scheduled/live/completed/cancelled) · ts` · `index(listing_id, starts_at)` | Live-занятие: сущность-указатель, НЕ пайплайн; запись обязательна при несовершеннолетних (донор Outschool, RAG:✅ P1.7) | DP-13 §2 (сц.3) |
| 19 | `mkt_author_ledger` | `author_profile_id → mkt_author_profiles · delta decimal(14,2) · balance_after decimal(14,2) · entry_type str(15) (sale_income/refund_reversal/payout/adjustment) · purchase_id? → mkt_purchases · payout_reference jsonb? · seq bigint generated always as identity unique · comment str? · created_at ts` · `index(author_profile_id, created_at)` · частичный unique: `unique(purchase_id) WHERE entry_type='sale_income'` | Append-only проводки автора по образцу `bil_credit_entries` (инв. 2/99); кредитный леджер не reuse-ится (другая валюта/держатели) | DP-13 §2 (сц.6) |

### 1.2 Additive-изменения существующих / v2-таблиц (3)

| # | Таблица | Изменение | Зачем (сценарий) | Источник |
|:-:|:--|:--|:--|:--|
| 20 | `idt_student_profiles` | БЕЗ новых колонок: deprecated-направление полей `school_id`/`region_id`/`grade` (остаются физически — additive-only §0; легаси-денорм B2C-эпохи, новый код не читает — инв. 76) | 1:1-профиль не может нести N школьных контекстов; истина школьного контекста — активные `idt_school_enrollments`/`idt_student_enrollments` (консолидация §3.1) | DP-09 D-1 (сц.3/8) |
| 21 | `jrn_parent_digest` (v2 §3.13, в коде не существует — правка v2-дизайна до первой миграции) | `unique(parent_id, student_id)` → функциональный уникальный индекс `(parent_id, student_id, COALESCE(school_id, ''))` (прецедент `idt_km_topic_unique`); семантика: строка per (родитель, ребёнок, школьный контекст), `school_id=NULL` — B2C | Ребёнок в 2 школах требует 2 school-scoped строки + B2C-строку (инв. 79) | DP-09 D-2 (сц.6) |
| 22 | `idt_student_enrollments` (as-is) | `+left_reason str(30)?` (провизорный enum §5; NULL = закрыто до ввода поля). При транскрипции P6 — слить в существующий §2-блок канона этой таблицы (там уже `school_id` от DP-01 D-B): multi-delta блок с inline-источниками | Причина закрытия класс-строки (`year_end`/`class_transfer`/`school_transfer`/`academic_leave`/`withdrawal`/`attestation_end`) — отличать rollover от посреди-годового движения без эвристик по датам; нужна отчётности движения (RAG:✅ P1.1) | DP-12 D-4 (сц.4/7) |

### 1.3 Enum / морф / seed-дельты без DDL (4)

| # | Цель | Изменение | Зачем (сценарий) | Источник |
|:-:|:--|:--|:--|:--|
| 23 | `set_definitions` (seed) | 5 новых ключей категории `clubs` (новое значение категорийного enum, additive): `clubs.student_self_enroll` bool=false · `clubs.enrollment_parent_approval` bool=true · `clubs.soc_facade_auto_create` bool=false · `clubs.follow_school_calendar` bool=true · `clubs.lesson_overlap_check_mode` enum(enforce/warn/off)=warn — все уровня school (полная таблица — DP-11 §4.2) | Развилки «кто записывает / родительский гейт / календарь / конфликт с уроками / автофасад» — настройками с дефолтом (D16), не хардкодом | DP-11 D-7 (сц.1/4/5/10) |
| 24 | `crs_courses.scope` | additive значение enum — `author_marketplace` | Учебный объект автора живёт в `crs_` штатно, но контур обязан быть различим (разная модерация и владение) | DP-13 A-1 (сц.2) |
| 25 | `mod_reports` `uuidMorphs(reportable)` | additive морф-цель — `mkt_listings` | Жалобы на опубликованный курс — общий модерационный контур, не параллельный механизм | DP-13 A-2 (сц.7) |
| 26 | `idt_consents.type` | additive значение enum — `marketplace_live_participation` (платформенный тип, `school_id=NULL`, даёт родитель) | Live-занятие ребёнка с внешним взрослым + запись экрана — новая consent-плоскость, существующие типы её не несут | DP-13 A-3 (сц.8) |

### 1.4 Дельты ревизии канона P0.7 — контингент и аттестация (12)

Нумерация СКВОЗНАЯ с §1.1–§1.3 (двойной учёт дельт запрещён): волна EDUFY-2
заняла 1–26, ревизия `P0.7` плана `2026.08.06-EDUFY-BUILD` занимает **27–38**.
Источники — находки аудита канона F-36/F-37/F-38/F-40/F-41
(`plans/2026.08.06-EDUFY-BUILD/findings/canon-revision-audit.md`); полный DDL с
CHECK'ами и обоснованиями — канон `Database_Schema (Edufy).md` §3.18 (все формы
проверены исполнением на PostgreSQL 16.14).

| # | Таблица / изменение | Колонки / ключи | Зачем (находка) | Источник |
|:-:|:--|:--|:--|:--|
| 27 | `idt_enrollment_orders` (новая) | `school_id → org_schools · order_no str(50) · issued_on date · effective_on date? · order_type str(30) · subject_summary str(200)? · signed_by? → users · signer_position str(100)? · basis_ref str(200)? · is_external bool=false · external_issuer str(200)? · file_id? → att_files · signature_ref str(100)? · ts` · `unique(school_id, order_no, EXTRACT(YEAR FROM issued_on))` | Приказы жили свободными строками `str(100)`: ни документа, ни подписанта, ни типа акта — личное дело собрать не из чего, надзорная проверка не отвечается | F-41; канон §3.18 |
| 28 | `idt_education_documents` (новая) | Книга регистрации выданных аттестатов/дубликатов: `level · doc_kind · with_honors · blank_number unique · registry_no · issued_on · order_id? · issued_by · receipt_kind? · received_at? · postal_ref? · replaces_document_id? (self) · file_id? · ts` · `unique(school_id, level, registry_no)` | Выдача документа об образовании не фиксировалась нигде; «доля получивших аттестаты» ОО-1 была невычислима. Состав — закрытый перечень пп. 17–18 приказа Минпросвещения № 546 | F-37/F-41; канон §3.18 |
| 29 | `jrn_academic_debts` (новая) | `school_id · student_id · class_subject_id · academic_year_id · term_id? · origin_mark_id? · opened_on · deadline_on · status · resolution? · resolved_on? · attempts_used · created_by · ts` · `UNIQUE NULLS NOT DISTINCT (student_id, class_subject_id, academic_year_id, term_id)` | Условный перевод (273-ФЗ ст. 58 ч. 8) не имел носителя долга: «кто и когда обязан его закрыть» ответа не имело | F-36; канон §3.18 |
| 30 | `jrn_academic_debt_attempts` (новая) | `debt_id · attempt_no (1..2) · scheduled_on · held_on? · by_commission · commission_ref? · result? · mark_id? · recorded_by? · ts` · `unique(debt_id, attempt_no)` · `CHECK (by_commission = (attempt_no = 2))` | «Не более двух раз, вторая — комиссией» (ст. 58 ч. 5/6) выражается только per-attempt строкой | F-36; канон §3.18 |
| 31 | `jrn_gia_admissions` (новая) | `school_id · student_id · academic_year_id · level · status · no_academic_debt · curriculum_completed · annual_marks_ok · entrance_test_kind? · entrance_test_result? · decided_on? · order_id? · comment? · ts` · `unique(student_id, academic_year_id, level)` | Guard `promotion.graduate` проверял только «класс последний» — выпуск без допуска к ГИА был возможен | F-37; канон §3.18 |
| 32 | `jrn_gia_results` (новая) | `school_id · student_id · admission_id · discipline_id · exam_form · attempt · held_on · score? · mark? · passed? · external_ref? · ts` · `unique(admission_id, discipline_id, attempt)` | Строка ОО-1 «результаты ГИА» была объявленным обязательством без источника | F-37/F-40; канон §3.18 |
| 33 | `jrn_absence_episodes` (новая) | `school_id · student_id · starts_on · ends_on? · reason · excuse_kind? · document_file_id? · status · declared_by · confirmed_by? · confirmed_at? · comment? · ts` · partial unique открытого эпизода | Пропуск за период требовал ~60 строк `jrn_attendance` и файл на каждую; ретро-применение справки каноном не описывалось | F-38; канон §3.18 |
| 34 | `idt_student_enrollments` | `+conditional_promotion bool=false` · `+entry_order_id? → idt_enrollment_orders` · `+exit_order_id? → idt_enrollment_orders` · новое значение `left_reason='debt_not_liquidated'` | Носитель условного перевода (снимок основания, не второй статус) и ссылки на распорядительные акты класс-зерна | F-36/F-41; канон §1 |
| 35 | `idt_school_enrollments` | `entry_order_ref`/`exit_order_ref` **СНЯТЫ** → `entry_order_id`/`exit_order_id → idt_enrollment_orders`; `CHECK (exit_order_id IS NULL OR status='left')` | Один носитель факта (§0.5 п. 4): текст и ссылка одновременно расходятся молча. Висячие текстовые ссылки в FSM-01/02/04/08, `99_PROCESS_COVERAGE.md`, `30_roadmap/02_CHILD_PLANS.md` — долг класса A, адресат `P0.15` | F-41; канон §3.16 |
| 36 | `idt_student_transfers` | `exit_order_ref` **СНЯТ** → `exit_order_id → idt_enrollment_orders`; `+personal_file_released_on date?` · `+study_period_certificate_file_id? → att_files` | Факт выдачи личного дела и справки о периоде обучения (п. 8 Порядка перевода, приказ Минпросвещения № 240) носителя не имел | F-41; канон §3.16 |
| 37 | `jrn_attendance` | `+absence_episode_id? → jrn_absence_episodes` · `+source str(10)=manual (manual/episode)`; `marked_by` становится nullable; CHECK-пара происхождения строки | Строка, поставленная массово по справке, была неотличима от отметки учителя — обратное применение отменённой справки не имело за что зацепиться | F-38; канон §3.3 |
| 38 | `idt_school_staff` · `gov_school_contingent_snapshots` | На `idt_school_staff`: `+education_level str(30)?` · `+qualification_category str(20)?` · `+category_assigned_on date?` · `+teaching_started_on date?` · `+weekly_load_hours decimal(5,2)?`. На снапшоте: `+gia_participants_count` · `+gia_passed_count` · `+certificates_issued_count` · `+certificates_with_honors_count` · `+staff_by_category jsonb?` | Раздел 3 ОО-1 требует по каждому педагогу образование/категорию/стаж/нагрузку; носителя не было, форма заполнялась вручную вне системы. Раздел 2 (МТБ) выведен из периметра явным вердиктом — DP-10 §5 п. 5, канон §3.14 | F-40; канон §1/§3.14 |

### 1.5 Дельты ревизии канона P0.8 — организация учебного процесса (8)

Нумерация продолжает §1.4: `P0.8` занимает **39–46**. Источники — находки
F-34/F-35/F-39/F-42/F-43/F-44/F-45/F-46; полный DDL с CHECK'ами — канон
§3.1/§3.2/§3.3/§1 (формы проверены исполнением на PostgreSQL 16.14, врезка
«протокол `P0.8`» в начале §3.1).

| # | Таблица / изменение | Колонки / ключи | Зачем (находка) | Источник |
|:-:|:--|:--|:--|:--|
| 39 | `org_terms` | `+grade_from smallint?` · `+grade_to smallint?`; ключ → `UNIQUE NULLS NOT DISTINCT (academic_year_id, term_type, number, grade_from, grade_to)` · `EXCLUDE USING gist (academic_year_id WITH =, term_type WITH <>, int4range(grade_from, grade_to, '[]') WITH &&)` · CHECK'и парности и порядка границ | Ровно одна схема периодов на год школы: совмещение четвертей 5–9 и полугодий 10–11 невыразимо, `term_type` в ключ не входил | F-35; канон §3.1 |
| 40 | `org_calendar_days` | `+grade smallint?` · `+class_id? → org_classes`; `day_type` `+quarantine`/`+distance`; ключ → `UNIQUE NULLS NOT DISTINCT (school_id, date, grade, class_id)` · CHECK «уровень скоупа ровно один» | Исключение было атрибутом всей школы — вывести один класс из очного режима нечем; значений карантина/дистанта не существовало | F-34; канон §3.1 |
| 41 | `org_class_groups` | `+school_id → org_schools` · `+academic_year_id → org_academic_years` · `class_id` → **nullable** · `kind` `+profile`/`+stream`; ключ → `UNIQUE NULLS NOT DISTINCT (school_id, academic_year_id, class_id, name)` · CHECK «партиционные виды требуют класса» | Учебная группа ОБОБЩЕНА до school-scoped, а не продублирована второй сущностью: профильное обучение 10–11 и межклассовый поток были структурно невыразимы | F-39; канон §3.1 |
| 42 | `idt_class_subjects` | `class_id` → **nullable** · `+scale_id? → jrn_grade_scales` · CHECK `(class_id IS NULL) <> (group_id IS NULL)` | «Класс XOR группа» — один носитель аудитории (прежняя пара кодировала её дважды и лгала при межклассовой группе); шкала стала фактом преподавания | F-39/F-43; канон §1 |
| 43 | `sch_timetable_entries` | `class_id` → **nullable** · `+group_id? → org_class_groups` · CHECK-XOR аудитории · `+substitution_for_teacher_id? → users` · `+substitution_reason str(100)?` + CHECK-пара · частичный индекс по замещению | Межклассовая группа не попадала в сетку (`class_id NOT NULL`); клон-запись длительной замены была неотличима от штатного назначения | F-39/F-44; канон §3.2 |
| 44 | `jrn_class_sessions` | `class_id` → **nullable** · `+group_id? → org_class_groups` · CHECK-XOR аудитории · `+delivery_mode str(10)=onsite (onsite/remote)` | Третья таблица того же XOR; носитель правила «уроки создаются, режим = дистант» | F-39/F-34; канон §3.3 |
| 45 | `org_school_events` + `org_school_event_participants` (новые) | Событие: `school_id · academic_year_id? · title · event_kind · date · starts_at? · ends_at? · room_id? · place? · scope_grade? · scope_class_id? · organizer_id · status · minutes_file_id? · ts`. Участник: `event_id · user_id · participant_role · about_student_id? · status · invited_at? · responded_at? · marked_by? · ts` · `UNIQUE NULLS NOT DISTINCT (event_id, user_id, about_student_id)` | Школьное мероприятие с участниками и явкой не имело носителя: `day_type=event` — маркер дня, `tch_reports.kind=parent_meeting` — отчёт учителя. Донор формы — `org_club_sessions`/`org_club_attendance` (№9/№10) | F-45; канон §3.1 |
| 46 | Инварианты 13/14 + `sch.room_overlap_check_mode` | Предикат переформулирован: пересечение интервалов `sch_periods.starts_at..ends_at` вместо равенства `period_id`; инв. 14 — по пересечению АУДИТОРИЙ вместо равенства `class_id`. DDL-дельты нет — механизм: сервис + детектор-запрос | При нескольких сетках звонков конфликты не детектировались вовсе; после обобщения группы (№41) исключение «разные `group_id`» неверно в обе стороны | F-42; канон §5 |

**Вердикт без дельты:** **F-46** (питание, медкабинет) — «на вырост» (Could) с
обоснованием, записан в `05_CAPABILITY_MAP.md` §15 (строки 7/8 + врезка) и в
`research/01-audit-triage.md` §4. Носителей не заводится: медсведения —
спец-категория ПДн (152-ФЗ ст. 10), питание — самостоятельный учётный контур;
минимальный носитель без контура даёт данные, которым нельзя доверять.

**Инварианты ревизии** — канон §5, номера **106–113** (`P0.7`) и **114–117**
(`P0.8`); нумерация продолжает 103–105 `P0.5`. Инварианты **13/14
переформулированы** `P0.8` (номера сохранены — предикат заменён, не сущность).
`delta-schema-v2` §2 ниже фиксирует ТОЛЬКО номера волны EDUFY-2 74–102 и
правилом сквозной нумерации не является для номеров, присвоенных ревизией.

## 2. Канон нумерации инвариантов волны (74–102)

Последний присвоенный номер канона `02_DATA_MODEL.md` §5/§9.6 — **73**.
DP-10 и DP-11 авторились параллельно и оба заняли локальные 80–84/85;
DP-12/DP-13 маркировали инварианты провизорно (`TR-*`/`MK-*`) и делегировали
финализацию P2.5. **Эта таблица — единственный канон номеров**; локальные
номера в текстах DP — исторические, P6 при консолидации применяет маппинг
отсюда (DP-тексты не переписываются — additive-дисциплина документации).

| Канон № | Источник (локальный №) | Суть (полная формулировка — в DP-источнике) |
|:-:|:--|:--|
| 74 | DP-09 инв. 74 | Multi-school — платформенно легальное состояние; школьный контекст всегда извне, не «первым членством» |
| 75 | DP-09 инв. 75 | ≤1 активного класс-enrollment per (student, school); разные школы не ограничены (уточнение зёрен — §3.1) |
| 76 | DP-09 инв. 76 | `idt_student_profiles.school_id/region_id/grade` — легаси-денорм; истина — enrollments (уточнение зёрен — §3.1) |
| 77 | DP-09 инв. 77 | Карта знаний и AI-профиль — person-level; кросс-школьно виден только агрегат в рамках консентов читающего контекста |
| 78 | DP-09 инв. 78 | Платящий контекст `ai_tasks` — ровно один |
| 79 | DP-09 инв. 79 | `jrn_parent_digest` — строка per (родитель, ребёнок, школьный контекст) |
| 80 | DP-10 инв. 80 | Изоляция репетиторского контура от гос-агрегатов (платформенный; периметр дополнен `mkt_*` — §3.2) |
| 81 | DP-10 инв. 81 | Роль чиновника — read-only буквально (только `gov.*.view`) |
| 82 | DP-10 инв. 82 | Министерские витрины (`gov_*`) не содержат PII несовершеннолетних |
| 83 | DP-10 инв. 83 | Подчинение школы министерству — история close+open (`org_school_ministry_history`) |
| 84 | DP-10 инв. 84 | Школа без министерства невидима министерскому контуру |
| 85 | DP-11 лок. 80 | Членство в секции — close+open; единственность активного — сервис |
| 86 | DP-11 лок. 81 | Активация членства несовершеннолетнего в секции — родительский гейт |
| 87 | DP-11 лок. 82 | Права руководителя секции порождаются членством `org_club_staff` |
| 88 | DP-11 лок. 83 | Материализация занятий секции — паттерн инв. 15/16 |
| 89 | DP-11 лок. 84 | Секция ↔ соц-фасад — раздельные контуры |
| 90 | DP-11 лок. 85 | Секция ≠ подгруппа ≠ соц-сообщество; `org_clubs` не маппится на Ed-Fi Section |
| 91 | DP-12 TR-1 | Двухзерновая модель членства: класс-членство ⊂ школьное членство |
| 92 | DP-12 TR-2 | Школьный эпизод — close+open; ≤1 строки active/academic_leave per (student, school) — сервис |
| 93 | DP-12 TR-3 | Академразрыв — состояние, не выход: школьная строка живёт, класс-строки закрываются |
| 94 | DP-12 TR-4 | Перевод управляет только будущим (проекция инв. 55); матрица судеб DP-12 §2.3 — исчерпывающий канон |
| 95 | DP-12 TR-5 | Координатор перевода ≠ членство: факты членства несут только enrollment-строки |
| 96 | DP-12 TR-6 | Непрерывность enrollment — вывод из смежности строк, не флаг |
| 97 | DP-13 MK-1 | Маркетплейс — платформенный контур: `school_id` в `mkt_` не существует; входит в периметр инв. 80 |
| 98 | DP-13 MK-2 | Покупатель — только взрослый; доступ ребёнку назначается покупателем |
| 99 | DP-13 MK-3 | Деньги маркетплейса — append-only; `commission_rate` фиксируется в момент оплаты |
| 100 | DP-13 MK-4 | Публикация — только через модерацию (премодерация — платформенный safety-минимум) |
| 101 | DP-13 MK-5 | Live с несовершеннолетним — обязательная запись + consent `marketplace_live_participation` |
| 102 | DP-13 MK-6 | Снятие листинга не отменяет купленный доступ (исключение — safety-removal явным `revoked`) |

Счётчик: 29 инвариантов (74–102), коллизий нет. Ссылки между DP на локальные
номера читаются через эту таблицу (например, «инв. 80–81 DP-11» в handoff
DP-12 §5 №12 = канон 85–86; «инв. 82» в матрице DP-12 §2.3 = канон 82 DP-10 —
совпадает без маппинга).

### 2.1 Продолжение канона нумерации после волны (103–126)

Регистрация `P0.11`/F-80: номера, присвоенные ревизией канона ПОСЛЕ волны
EDUFY-2, до сих пор жили только в §5 БД-спеки — эта таблица объявляла себя
«единственным каноном номеров», но обрывалась на 102, и следующий автор не имел
машинного ответа на вопрос «какой номер свободен». Тела инвариантов —
по-прежнему в §5 БД-спеки; здесь только резервирование диапазонов и владелец.
Присвоенные номера не переприсваиваются (D13).

| Канон № | Присвоил | Тема |
|:-:|:--|:--|
| 103–105 | `P0.5` (F-78) | Возврат платежа · возврат покупки маркетплейса · идемпотентность выплаты автора |
| 106–113 | `P0.7` | Контингент и аттестация: условный перевод, ликвидация задолженности, допуск к ГИА, выпуск, книга регистрации документов, распорядительный акт, происхождение строки посещаемости, гос-агрегаты ОО-1 |
| 114–117 | `P0.8` | Организация учебного процесса: скоуп исключения календаря, аудитория «класс XOR группа», шкала оценивания, клон-запись замещения |
| 118–125 | `P0.9` | Шина доменных событий и границы модулей: outbox в одной транзакции, единственный владелец ретраев, идемпотентность потребителя, dead-letter, запись по карте владения, неймспейс события, точка расширения сквозного модуля, payload без ПДн |
| 126 | `P0.11` (F-79) | Отзыв консента `media_publication` порождает обязательную review-задачу депубликации со сроком — целевое исключение из инв. 55 |
| 127–137 | `P0.12` (F-84…F-98) | Детская безопасность и изоляция контуров: связь покупателя с ребёнком (127) · санкция автора гасит старт live (128) · допуск club-staff к несовершеннолетним (129) · read-событие на Sensitive-PII-поверхности (130) · запрет catch-all `jsonb` в `gov_` (131) · доступ к PENDING-снапшоту по открытому кейсу с TTL (132) · person-level AI-артефакты в каскадной матрице (133) · конечный retention-дефолт ПДн (134) · deny-by-default `msg_policies` (135) · сессия не завершается без записи (136) · допуск чиновника со сроком и аудитом (137) |

**Следующий свободный номер — 138.** Диапазон 59–73 занят (контент-движок и
real-time-tutor, консолидация P7.8) и с `P0.11`/F-80 физически лежит в §5 между
9–58 и 74–102, а не в приложении §9.6.

## 3. Консолидации, делегированные проходами P2.5

### 3.1 Инв. 75/76 × TR-1 (зёрна членства)

DP-09 формулировал «источник истины школьного контекста — активные
`idt_student_enrollments`» до появления школьного зерна (DP-12).
Консолидированное чтение (канон для P6): **источник истины школьного
контекста — семейство enrollment-строк обоих зёрен**: статус контингента /
форма обучения / основания — `idt_school_enrollments`; класс/параллель —
`idt_student_enrollments` + `org_classes.grade`. Класс-членство ⊂ школьное
членство (инв. 91). Смысл инв. 75/76 не меняется — уточняется носитель.

### 3.2 Инв. 80 × MK-1 (периметр изоляции гос-контура)

DP-10 перечислял состав изолируемого B2C-контура до появления домена `mkt_`
(параллельный авторинг). Консолидированный периметр инв. 80 (канон для P6):
`tut_*`, `crs_*`-прогресс B2C, `ai_*` с `school_id=NULL`, B2C-`bil_`-держатели,
person-level сущности (`idt_knowledge_map`, `idt_student_profiles`) **и весь
домен `mkt_*`** (инв. 97). Совместимо by construction: в `mkt_` нет
`school_id`, enforcement-точка 80(а) («только school-scoped источники») его
уже исключает; перечень дополнен для проверяемости 80(б).

**Форма 80(б) переработана в ALLOWLIST (`P0.12`/F-90).** Перечень выше —
ЗАПРЕТИТЕЛЬНЫЙ, то есть grep-линтер видел ровно те префиксы, которые кто-то
заранее вписал. Два контура в него не попали: `lsn_*` (B2C-урочный) и
`parent_dashboards`. Это не «недосмотр списка», а дыра механизма:
`lsn_lessons` несёт `class_id`/`school_id`, то есть ФОРМАЛЬНО является
school-scoped источником — 80(а) его не отсекает, а 80(б) не видит, и
репетиторская активность семьи уезжала бы в министерский агрегат при двух
зелёных проверках. Новая форма enforcement:

- **80(б) сверяет источники кода `gov_*` с ALLOWLIST РАЗРЕШЁННЫХ** (реестр —
  строка 80 enforcement-реестра §5 БД-спеки): `jrn_attendance` ·
  `jrn_marks` · `idt_school_enrollments` · `idt_student_enrollments` ·
  `idt_school_staff` · `org_classes` · `org_schools` ·
  `org_school_ministry_history` · `jrn_gia_admissions` · `jrn_gia_results` ·
  `idt_education_documents`. Источник вне списка — красный по умолчанию;
  пополнение списка ЯВНОЕ, с обоснованием, и потому видимо в ревью.
- **Изолируемый периметр дополнен поимённо** (для читаемости и для инв. 133):
  `lsn_*`, `parent_dashboards`, `ai_sessions`, `ai_vlm_results`. Последние два
  формально покрывались `ai_*` только при `school_id=NULL`, а у `ai_sessions`
  школьный контекст бывает непустым — общий префикс их не изолировал.
- **Негатив-проверка обязательна** (класс дефекта «вакуумно-зелёный гейт»):
  тест подкладывает чтение `lsn_lessons` из кода `gov_`-витрины и требует
  красного.

## 4. Сверка дельт на взаимные конфликты (результат)

Возвратов item-источникам не потребовалось, эскалаций нет. Проверено:

1. **Нумерация инвариантов** DP-10/DP-11 (оба локально 80–84/85) —
   анонсированная коллизия параллельного авторинга, разрешена маппингом §2.
   Доменного конфликта нет (правила не противоречат, пересечения предметов нет).
2. **Периметр изоляции** MK-1 ↔ инв. 80 — консолидировано §3.2, конфликт
   отсутствует (mkt_ структурно вне school-scoped источников).
3. **Зёрна членства** TR-1 ↔ инв. 75/76 — уточнение, не противоречие (§3.1).
4. **Счётчики движения** `gov_school_contingent_snapshots` (№4) ←
   `idt_school_enrollments` (№11): DP-10 проектировал снапшот до DP-12;
   DP-12 §6.3 закрыл источник подсчёта (`entry_basis`/`exit_basis` по датам).
   Взаимодополнение, кросс-связь зафиксирована в №4.
5. **Секции при переводе**: DP-11 сц.8 ↔ DP-12 §2.3 (строка
   `org_club_members`) — согласованы: школьные членства закрываются шагом
   процесса (не автокаскадом), внешкольные не затрагиваются.
6. **Digest**: DP-09 D-2 (№21) ↔ DP-12 §2.3 (строка `jrn_parent_digest`) —
   согласованы через инв. 79.
7. **Паттерн «единственность активного — сервис, без DB-unique»** повторён в
   инв. 75/85/92 — единообразен; риск гонок вынесен в pre-mortem
   (`artifacts/P2-premortem.md`, кластер К-3 → митигация М-3, адресат P6).
8. **Имена таблиц**: 19 новых — коллизий между собой и с as-is/v2 реестром
   нет; новые префиксы `gov_`/`mkt_` не пересекаются с существующими.
9. **`set_`-ключи**: только DP-11 (5, категория `clubs`); DP-09/10/12/13 —
   по 0 с явными отклонениями развилок. Коллизий ключей нет.
10. **Consent-плоскость**: DP-11 — новый тип не заводится (родительский гейт
    статусом), DP-13 — новый платформенный тип (№26); предметы не
    пересекаются (учебное членство vs live-занятие с внешним взрослым).

## 5. Провизорные enum'ы волны (финализация — P3-FSM и P6; реестр DP-12 §4.3)

| Enum (кандидат) | Значения (провизорно) | Носитель | Финализирует |
|:--|:--|:--|:--|
| SchoolEnrollmentStatus | active, academic_leave, left | №11 `status` | P6 |
| EducationForm | full_time, part_time, distance, family, self_education | №11 `education_form` | юр-пакет + P6 |
| EnrollmentEntryBasis | initial, transfer_in, re_enrollment | №11 `entry_basis` | P6 |
| EnrollmentExitBasis | transfer, graduation, parent_decision, family_education, unknown, other | №11 `exit_basis` | P6 (additive-расширяем) |
| StudentTransferStatus | draft, pending_donor, pending_recipient, approved, completed, cancelled | №12 `status` | **P3 (FSM №1)** |
| ClassEnrollmentLeftReason | year_end, class_transfer, school_transfer, academic_leave, withdrawal, attestation_end | №22 `left_reason` | P6 |

Статус-наборы `mkt_*` (№14–19) и `org_club*` (№5–10) — в строках §1.1;
FSM-финализация статусов `mkt_submissions`/`mkt_listings` и
`org_club_members` — P3-кандидаты (DP-12 §5 №5/№12, DP-13 §0).

## 6. Чек-таблица покрытия тезисов inbox (§A/§C/§K + §B справочно)

| Тезис | Суть | Покрытие (DP/сценарии) | Дельта / инварианты (канон №) |
|:--|:--|:--|:--|
| §A т.1 | Учитель в 2+ школах | DP-09 сц.5 | без дельты (as-is несёт); инв. 74 |
| §A т.2 | Родитель — дети в разных школах | DP-09 сц.6 | №21; инв. 79 |
| §A т.3 | Ребёнок одновременно в N школах | DP-09 сц.1–4, 8–10 | №20; инв. 74–78 |
| §A т.4 | Секции first-class | DP-11 сц.1–10 | №5–10, №23; инв. 85–90 |
| §A т.5 | Остаточная 1:1-привязка → пересмотр identity | DP-09 §2: вердикт — ядро N:N (person-слой не нужен, D5-R), найдены 2 периферийные 1:1-точки, закрыты | №20–21; инв. 76 |
| §B т.6 | Процессы переходов — данные (FSM — P3) | DP-12 сц.1–12 (вкл. кандидатов research сверх ТЗ: семейное/экстернат, повторный год, rollover, re-enrollment) | №11–13, №22; инв. 91–96 |
| §B т.7 | Покрытие «и в БД, и в описаниях» | DP-12 §2.3 (матрица судеб) + §5 (handoff P3: 16 строк «процесс → структуры») | — |
| §B т.8 | Спец-модерация учителей | Вне P2 — владелец P3 (DP-12 §5 №4/№13; известная дыра `mod_appeals` — проектирует P3) | — |
| §C т.9 | Мин-во — вышестоящая read-only роль без доступа к репетиторству | DP-10 сц.1, 4–6, 8 | №1–4; инв. 80–82 |
| §C т.10 | Надшкольный контур (мин-во ⊃ школа ⊃ класс), жёсткая изоляция | DP-10 сц.2–4, 6–7 (вкл. обязательные «школа без мин-ва», «смена подчинения») | №2; инв. 80, 83–84 |
| §K т.21 | Репетиторы-участники: авторские курсы с ИИ, live, продажа | DP-13 сц.1–3, 5 | №14–15, 17–18, №24; инв. 97–98, 101 |
| §K т.22 | Публикация через модерацию, комиссия платформы | DP-13 сц.4, 6–7 | №16, 19, №25; инв. 99–100, 102 |
| §K т.23 | Схема «на вырост», тарифная сетка вне волны | DP-13 §0/§2: тарифных цифр нет, денежные колонки есть (`price`/`commission_rate` — значения в seed/config) | №15, 17 |

Каждый тезис §A/§C/§K имеет адрес; §B — данные покрыты (FSM и модерация
учителей — P3 по handoff DP-12 §5). Консент-дельта следствий §K — №26
(инв. 101). Молчаливых пропусков нет.

## 7. Вход для P6 (транскрипция полной схемы)

- §1 — исчерпывающий список дельт волны P2 (26); транскрибировать отсюда,
  в DP ходить только за сценарными обоснованиями.
- §2 — канон номеров инвариантов 74–102; формулировки брать из DP-источников
  с консолидациями §3.
- №22 слить с существующим §2-блоком канона `idt_student_enrollments`
  (multi-delta, inline-источники — образец §2 канона).
- Backfill-спека №11 — отдельный раздел P6 (митигация М-2 pre-mortem).
- Провизорные enum'ы §5 — реестр к финализации; `StudentTransferStatus`
  ждёт P3.
- Enforcement-реестр инвариантов 74–102 — обязательный раздел P6
  (митигация М-1 pre-mortem).
- Ограничения, зафиксированные явно (не дыры): per-school mute уведомлений —
  YAGNI (DP-09 §5.2); иерархия министерств не постулируется (DP-10 §5.2);
  waitlist секций — YAGNI (DP-11 §5.4); k-anonymity порог — после юр-вердикта
  (DP-10 §5.1).
