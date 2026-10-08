---
tags: [edufy, design, fsm, statecraft, process-spec, coverage-matrix]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P3.5
moved-from: plans/EDUFY-2/root/10_design/processes/99_PROCESS_COVERAGE.md
---

# 99 — Матрица покрытия процессов (§B/§8/§K) ↔ FSM ↔ данные ↔ AC

**Статус этой таблицы — покрытие проектной спецификацией.** Он не означает,
что требование реализовано или тест прошёл. Runtime case, test ID, команда,
revision и evidence ведутся в [SCENARIO_CATALOG.md](SCENARIO_CATALOG.md);
статусная политика — в [Test_Strategy.md](../../Test_Strategy.md).

**Актуализация P5.5 attempt 2 / E9 (2026-09-27):** числовая таблица ниже —
исторический снимок дизайна. Прямой обход актуальных §3/§4/§8 всех FSM даёт
**14 файлов / 106 состояний / 130 рёбер / 86 AC** (FSM-03: 21/24/10;
FSM-06: 5/7/6; FSM-09: 5/7/11). FSM-23 runtime gap первой попытки
закрыт P5.6 (E7). Девять producer repairs INV-12/105/107/110/111/126/132/133/139
приняты P5.7–P5.10; две новые enrollment notification проверки закрывают
FSM-01 AC-1 и FSM-04 AC-1, а остальные полные clauses остаются subject to
semantic reconciliation. Числовой Government subset отремонтирован. На одном
финальном manifest Analytics/Government/Files/Notifications с consumers прошли
97/334, 81/304, 838/4054 и 51/275; failures/errors/skips = 0. Текущая
оценка остаётся RED по B1–B4 и D1,
а также по неполным доказательствам ledger; актуальные статусы и evidence:
[SCENARIO_CATALOG.md](SCENARIO_CATALOG.md) и
[отчёт P5.5](../../../../plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-coverage-reconciliation.md).
Исторические обозначения «P6» ниже относятся к старому плану дизайна и
не разрешают перенос недостающей реализации в recovery-фазу FOUNDATION.

Гейт фазы P3. Собрано обходом файлов `ls root/10_design/processes/FSM-*.md`
(12 файлов на момент сборки — см. §4). Источник разбора кандидатов P1.6 —
`FSM-07_city-relocation.md` §9 (дословный перенос, не пересказ). Источник
Delta-candidates — §7 каждой FSM-спеки (дословный перенос).

## 1. Матрица покрытия: процесс ↔ FSM ↔ носители ↔ AC ↔ вердикт

Носитель состояний/рёбер указан ссылкой на разделы «3. Состояния»/«4. Рёбра»/
«6. Данные» каждой FSM-спеки (там — конкретные `таблица.поле=значение`);
здесь агрегированы количества и итоговый вердикт по процессу. Вердикт
`дыра-схемы (→ Delta-candidate)` = у процесса есть ≥1 состояние/ребро без
носителя в текущей схеме, зафиксированное как Delta-candidate (не блокирует
закрытие — вход P6). Третий вердикт закрытого enum (содержательная дыра
топологии/Guard/Policy, требующая эскалации) в матрице не встречается — таких
не найдено (см. §5).

| # | Процесс | FSM-файл | Item | Состояний | Рёбер | Носители (все ли есть) | Delta-candidates | AC | Вердикт |
|:-:|:--|:--|:--|:-:|:-:|:--|:-:|:-:|:--|
| 1 | Зачисление ученика в школу | `FSM-01_student-enrollment.md` | P3.1 (эталон) | 6 | 7 | `pub_enrollment_requests`/`idt_school_enrollments`/`org_class_groups` — все состояния и рёбра имеют носителя; 4 состояния/связи без носителя зафиксированы | 4 (доп. enum-значения + 2 nullable FK на `pub_enrollment_requests`) | 5 | покрыт (дыра-схемы → Delta-candidate) |
| 2 | Перевод между школами | `FSM-02_school-transfer.md` | P3.1 (эталон) | 6 | 9 | `idt_student_transfers`/`idt_school_enrollments` — носители есть; 2 факта без структурного носителя (дата/реквизит выхода, причина отказа) | 2 (nullable колонки `idt_student_transfers`) | 5 | покрыт (дыра-схемы → Delta-candidate) |
| 3 | Курс репетитора: создание→модерация→публикация→продажа | `FSM-03_tutor-course-lifecycle.md` | P3.1 (эталон) | 17 | 20 | `mkt_submissions`/`mkt_listings`/`mkt_purchases` (P2 §K; учебный объект — `crs_courses` as-is) — носители есть; версионирование ремодерации и индексируемый verdict — кандидаты | 2 (опциональная таблица версий + nullable колонка `mkt_submissions`) | 6 | покрыт (дыра-схемы → Delta-candidate) |
| 4 | Отчисление ученика | `FSM-04_student-expulsion.md` | P3.2 | 6 | 5 | `idt_school_enrollments` — носители есть; координатор многошагового процесса и 2 enum-значения (`graduation`, `school_decision`) — кандидаты | 3 (новая координатор-таблица + 2 enum-значения) | 5 | покрыт (дыра-схемы → Delta-candidate) |
| 5 | Внутришкольный перевод (класс/подгруппа) | `FSM-05_intra-school-transfer.md` | P3.2 | 7 | 7 | `org_class_group_members` — носители есть; координатор процесса и история смен подгруппы — кандидаты (второй — «на вырост», deletion-test не пройден однозначно) | 2 (новая координатор-таблица + опциональная история) | 5 | покрыт (дыра-схемы → Delta-candidate) |
| 6 | Запись/выход из секции | `FSM-06_section-enrollment.md` | P3.2 | 5 | 6 | `org_club_members` — носители есть; структурированная причина отказа/исключения — кандидат | 1 (nullable колонка `org_club_members`) | 5 | покрыт (дыра-схемы → Delta-candidate) |
| 7 | Переезд/смена города | `FSM-07_city-relocation.md` | P3.3 | 4 | 1 (router, ссылки на чужие рёбра по имени) | носители есть целиком; намеренно НЕ вводится intake-сущность (DP-12 §3 deletion-test) | — (явный отказ от кандидата, зафиксирован) | 5 | покрыт |
| 8 | Академический отпуск | `FSM-08_academic-leave.md` | P3.3 | 4 | 5 | `idt_enrollment_leaves` — носители есть; явный шаг закрытия эпизода при выходе через чужие рёбра — процессное (не DDL) требование, выполнено: Action `transfer.complete` (FSM-02 §4) и `expulsion.finalize` (FSM-04 §4) перечисляют закрытие явно | 1 (процессное требование к Action FSM-02/FSM-04 — выполнено, P6 не требует) | 5 | покрыт |
| 9 | Годовой переход (перевод в след. класс/второгодничество/выпуск) | `FSM-09_year-promotion.md` | P3.3 | 4 | 3 | `idt_school_enrollments`/`org_class_groups` — носители есть; alumni-сущность явно вне волны (зафиксирована, не спроектирована) | 1 (вне волны, кандидат следующего прохода) | 6 | покрыт |
| 10 | Смена формы обучения (вкл. семейное/экстернат) | `FSM-10_education-form-change.md` | P3.3 | 7 | 5 | `idt_school_enrollments.education_form`/аттестационная машина на `idt_student_enrollments` — носители есть; 1 enum-значение (`form_change`) — кандидат | 1 (доп. enum-значение) | 7 | покрыт (дыра-схемы → Delta-candidate) |
| 11 | Верификация/допуск учителя (§8) | `FSM-20_teacher-vetting.md` | P3.4 | 8 | 13 | `idt_school_staff` + пре-скрин SocKit/ModKit (замороженный контракт) — топология есть; машина `verification` (`idt_staff_verifications`) и seed-таймаут — кандидаты | 2 (новая таблица + seed-данные) | 5 | покрыт (дыра-схемы → Delta-candidate) |
| 12 | Санкции учителя (§8) | `FSM-21_teacher-sanctions.md` | P3.4 | 11 | 12 | `mod_sanctions` — топология есть; статус/kind-расширение, `mod_appeals` (известная дыра `delta-schema-v2.md` §6), seed-окно апелляции — кандидаты | 3 (доп. колонка/enum + новая таблица + seed-данные) | 5 | покрыт (дыра-схемы → Delta-candidate) |
| 13 | **Допуск руководителя секции к несовершеннолетним** (`P0.12`/F-86) | `FSM-22_club-staff-vetting.md` | P0.12 | 8 | 14 | `org_club_staff_verifications` + `org_club_staff.verification_id` — носители заведены тем же item'ом (§3.15 БД-спеки), пре-скрин — замороженный контракт SOCKIT v1.2 | — (собственных нет: носитель создан, таймаут-ключ переиспользован от FSM-20) | 6 | покрыт |
| 14 | **Допуск чиновника к министерскому контуру** (`P0.12`/F-97) | `FSM-23_gov-staff-appointment.md` | P0.12 | 8 | 14 | Дизайн требует `idt_ministry_staff_verifications` + `idt_ministry_staff.verification_id`/`expires_at`; config carrier `gov.appointment_max_months` существует, но P5.5 установил, что schema/transition/job runtime его не применяет | runtime implementation gap: schema + policy enforcement + named transitions/job | 6 | **исторический gap SC-GOV-009; закрыт P5.6/E7** |

**Дополнение `P0.12` (ревизия безопасности).** Строки 13–14 заведены НЕ фазой P3, а
ревизией канона: два Blocker'а (F-86/F-97) описывали допуск ВЗРОСЛОГО к детям и к данным
всех школ юрисдикции как процесс, которого не существует. Обе спецификации построены по образцу
`FSM-20` (D5), но P5.5 attempt 1 подтвердил runtime carrier только для FSM-22;
FSM-23 gap впоследствии закрыт P5.6/E7. Отдельно: `FSM-03` получил ЧЕТВЁРТУЮ машину (`session`,
`mkt_live_sessions.status` — 4 состояния, 4 ребра, F-85/F-96), поэтому её счёт входит в
строку 3, а не заводит новую.

**Исторический итог (заменён сверкой выше):** 14 FSM-файлов, 101 состояние, 121 ребро, 76 AC (суммы колонок
таблицы §1; ≥3 AC в каждом файле). Тринадцать процессов имеют runtime carrier
либо ранее классифицированные Delta-candidates. FSM-23 имеет критическую
runtime-дыру SC-GOV-009 и не считается покрытым до появления schema/policy/
transition carriers и исполняемых acceptance tests. Подробное evidence:
`plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-coverage-reconciliation.md`.

## 2. Кандидаты процессов P1.6 — сверка исходов

Источник — `findings/P1-synthesis-inputs.md` §«Входы для P3» (16 кандидатов).
Таблица — дословный перенос разбора `FSM-07_city-relocation.md` §9 (единственный
источник по канону P3.3 Implementation Rules); здесь агрегирована для сквозного
обзора фазы.

| # | Процесс-кандидат | Приоритет | Исход |
|:-:|:--|:--|:--|
| 1 | Перевод в другую школу (в т.ч. смена города) | high | покрыт `FSM-02` (P3.1, эталон) |
| 2 | Зачисление первичное | high | покрыт `FSM-01` (P3.1, эталон) |
| 3 | Отчисление/выбытие | high | покрыт `FSM-04` (P3.2) |
| 4 | Модерация учителя (§8) | high | покрыт `FSM-20`/`FSM-21` (P3.4) |
| 5 | Курс автора (§K) | medium | покрыт `FSM-03` (P3.1, эталон) |
| 6 | Академический отпуск | medium | покрыт `FSM-08_academic-leave.md` (P3.3) |
| 7 | Восстановление после выбытия / re-enrollment | medium | покрыт `FSM-01` (P3.1) — `entry_basis=re_enrollment`, отдельного ребра/FSM не требует (edge-case 4 FSM-01) |
| 8 | Семейное обучение (переход на/с, периодическая аттестация) | medium | покрыт `FSM-10_education-form-change.md` (P3.3) — аттестационная под-машина |
| 9 | Повторный год обучения (grade retention) | medium | покрыт `FSM-09_year-promotion.md` (P3.3) |
| 10 | Летний/межгодовой перевод (rollover) | medium | покрыт `FSM-09_year-promotion.md` (P3.3) |
| 11 | Смена формы обучения (очная/заочная/дистант) | medium | покрыт `FSM-10_education-form-change.md` (P3.3) |
| 12 | Членство в секции/кружке | medium | покрыт `FSM-06` (P3.2) |
| 13 | Апелляция решения модерации (post-screen UGC) | medium | **вне scope волны P3** — контур `mod_appeals` для UGC-контента, владелец P4 (Phase P3 Context явно исключает FSM соцсети/мессенджера); апелляция САНКЦИИ учителя покрыта `FSM-21` (ветка «восстановление»), апелляция по контенту — P4/`mod_reports` as-is |
| 14 | Экстернат | low | покрыт `FSM-10_education-form-change.md` (P3.3) — `education_form=self_education`, та же аттестационная под-машина, что и №8; юр-детали `[UNVERIFIED]` (DP-12 §6.1) |
| 15 | Асимметричная жалоба «от учителя» на администрацию | low | **вне scope волны** — платформа не разбирает и не судит администрацию школы (несущий вывод §8, findings P1 «Входы для P4»); Delta-candidate следующей волны при появлении продуктовой потребности |
| 16 | Approval-workflow как переиспользуемый под-паттерн | high (поперечный) | покрыт `FSM-02` (P3.1) как форма тиражирования; `FSM-20` — следующее тиражирование той же формы; `FSM-07` переиспользует точечно как router |

Все 16 кандидатов имеют исход. Ни одного молчаливого пропуска.

## 3. Замороженные контракты SOCKIT — сверка

`contract-sockit-moderation-prescreen.md` / `sockit-moderation-prescreen.schema.json`
(v1.1) потребляется процессом `FSM-20_teacher-vetting.md`. Все значения enum
`verdict` замаппированы:

| Verdict (схема) | Тип сообщения | Ребро FSM-20 |
|:--|:--|:--|
| `allow` | `PrescreenResponse` (синхронный) | `vetting.prescreen_allow` |
| `hold` | `PrescreenResponse` (синхронный) | `vetting.prescreen_hold` |
| `reject` | `PrescreenResponse` (синхронный) | `vetting.prescreen_reject` |
| `allow` | `ModerationResolution` (асинхронное закрытие hold) | `vetting.prescreen_resolved_allow` |
| `reject` | `ModerationResolution` (асинхронное закрытие hold) | `vetting.prescreen_resolved_reject` |

Дыр контракта не найдено (согласовано с `findings/P1-synthesis-inputs.md`
§«Входы для P4»: «Дыр в замороженных контрактах SocKit/ModKit research НЕ
нашёл»). Кандидатов правки SOCKIT в рамках P3 — нет.

## 4. Delta-candidates для P6 (агрегат, дословный перенос)

Источник каждой строки — `FSM-NN §7 Delta-candidates`. Порядок — по номеру FSM.

### FSM-01 (`enrollment`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `pub_enrollment_requests.status` +значение `approved` | состояние `approved` (решение принято, членство не активно — edge-case 7) не имеет носителя; активная строка членства с будущей датой ломает счётчики контингента | additive enum-значение |
| 2 | `pub_enrollment_requests.status` +значение `cancelled` | отзыв заявителем семантически ≠ `rejected` (отказ школы); различие нужно воронке витрины и отчётности | additive enum-значение |
| 3 | `pub_enrollment_requests.enrollment_id? → idt_school_enrollments` | аудит-связь «лид → членство»; сейчас связь только косвенная через audit_log | additive nullable FK |
| 4 | `pub_enrollment_requests.student_user_id? → users` | линковка заявки на созданный аккаунт ребёнка до активации | additive nullable FK |

### FSM-02 (`transfer`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `idt_student_transfers.+agreed_exit_date date?` и `+exit_order_ref str(100)?` | `donor_release` фиксирует согласованную дату/реквизит ДО закрытия донорской строки; сейчас — только audit_log | additive nullable колонки |
| 2 | `idt_student_transfers.+resolution_note str(200)?` | причина отказа приёмника/отмены; `reason` занят обоснованием самой заявки | additive nullable колонка |

### FSM-03 (`course`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | Версионирование публикуемого контента курса (снапшот/версия при `course.publish`) | бесшовная ремодерация правок published-курса; «на вырост» — P6 решает, вводить ли сейчас | новая таблица (опционально) |
| 2 | `mkt_submissions.+prescreen_verdict str(20)?` | приоритизация очереди `in_review` — сейчас verdict читается из payload `ai_tasks` (json), не индексируется | additive nullable колонка |

### FSM-04 (`expulsion`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | Координатор процесса выбытия (`student_id`, `school_id`, `enrollment_id → idt_school_enrollments`, `status`, `basis_hint`, `initiated_by`, `reason?`, `requested_at`, `resolved_at?`) | состояния `requested`/`in_review`/`approved` не имеют носителя — многошаговый процесс неотличим от мгновенного `UPDATE status` | additive новая таблица |
| 2 | `idt_school_enrollments.left_reason` +значение `graduation` | выпуск смешан с добровольным/принудительным выбытием (`withdrawal`); отчётности контингента нужен точный источник | additive enum-значение |
| 3 | `idt_school_enrollments.exit_basis` +значение `school_decision` | дисциплинарное/административное отчисление (273-ФЗ ст. 61) ≠ `other` | additive enum-значение |

### FSM-05 (`class_transfer`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | Координатор внутришкольного перевода (`student_id`, `from_class_id`, `to_class_id`, `status`, `initiated_by`, `reason?`, `requested_at`, `resolved_at?`) | состояния `requested`/`approved` не имеют носителя (прецедент FSM-01/FSM-04) | additive новая таблица |
| 2 | `org_class_group_members.+history` (append-only лог смен подгруппы) | DELETE+INSERT не оставляет структурной истории — только audit_log | новая таблица «на вырост» (deletion-test не пройден однозначно) |

### FSM-06 (`club`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `org_club_members.+reason str(200)?` | причина отклонения/исключения — родителю в уведомление; сейчас только audit_log | additive nullable колонка |

### FSM-07 (`relocation`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| — | Намеренно НЕ предлагается отдельная intake-сущность «заявлено о переезде» — DP-12 §3 deletion-test отклонил структуры смены города | — | — |

### FSM-08 (`leave`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | Явный шаг закрытия `idt_enrollment_leaves` (`ended_at`) при завершении школьной строки через чужие рёбра (`transfer.complete`/`expulsion.finalize` из `academic_leave`) | без него открытый эпизод отпуска «переживёт» закрытую школьную строку | процессное требование к Action `FSM-02`/`FSM-04` (не DDL). **Статус: выполнено** (FSM-02 §4 доукомплектован фиксом аудита P3; FSM-04 §4 перечислял с P3.2) — действий P6 не требует |

### FSM-09 (`promotion`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | Alumni-сущность/остаточный доступ выпускника | продуктовая функция, вне волны — зафиксировано, не спроектировано | вне волны, кандидат следующего прохода |

### FSM-10 (`form`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `ClassEnrollmentLeftReason` +значение `form_change` | `form.switch_to_alternative` закрывает активную класс-строку без закрытия школьной строки — семантика отличается от всех существующих значений | additive enum-значение |

### FSM-20 (`vetting`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `idt_staff_verifications` (`school_staff_id → idt_school_staff · status · request_id? · case_id? · reviewed_by? → users · review_notes text? · resolved_at ts? · reused_from_verification_id? → idt_staff_verifications (self) · documents jsonb?`, частичный unique `(school_staff_id) WHERE status NOT IN ('approved','rejected','withdrawn')`) | носитель машины `verification`; таблицы в схеме сегодня нет | новая таблица |
| 2 | `set_definitions` (seed) — `ai.vetting_prescreen_hold_timeout_minutes` int | таймаут-политика асинхронной резолюции `hold` не определена контрактом | seed-данные |

### FSM-21 (`sanctions`)
| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `mod_sanctions.+status str(10)=active (active/revoked/expired)` + 2 новых значения `kind` (`warning`, `teaching_suspension`) | носитель машины `sanction`; as-is таблица не несёт явного статуса, `kind` не различает предупреждение и приостановку преподавания от UGC-санкций | additive колонка + additive enum-значения |
| 2 | `mod_appeals` (`sanction_id → mod_sanctions · submitted_by → users · status · reviewed_by? → users · resolution_notes text? · resolved_at ts? · ts`, unique `(sanction_id)`) | носитель машины `appeal`; известная дыра `delta-schema-v2.md` §6 | новая таблица |
| 3 | `set_definitions` (seed) — `mod.teacher_appeal_window_days` int, дефолт 30 (донор Roblox, RAG:✅ P1.4) | окно подачи апелляции — носителя-константы в схеме нет | seed-данные |

**Итого агрегат:** 22 нумерованных Delta-candidates (пересчитано обходом §7
всех FSM-файлов после фиксов аудита P3: 4+2+2+3+2+1+0+1+1+1+2+3): 20 —
additive/новая-таблица/seed (реальный объём работы P6) + 1 процессное
требование к Action соседних FSM (FSM-08 №1 — **выполнено** правками FSM-02/
FSM-04, действий P6 не требует) + 1 явно вынесенный вне волны (FSM-09 №1);
плюс 1 явный отказ от кандидата (FSM-07, строка без номера). Единый
детерминированный вход P6, повторный обход всех FSM-спек P6 не требуется.

## 5. Точечные правки по итогам сверки

Во всех файлах присутствуют канонические 9–10 секций, ≥3 AC, раздел
«Delta-candidates», 0 маркеров-заглушек незакрытых вопросов (нулевой греп по
всей директории — см. §6); P3.2–P3.4 несут отметки чек-листа самопроверки в
конце (§7 паттерна — обязателен для P3.2–P3.4); эталоны P3.1
(`FSM-01`–`FSM-03`) отметки чек-листа не несут по дизайну паттерна (§7:
«обязателен для P3.2–P3.4», эталоны им не покрываются — не дефект). Развилка
«платформенная vs пошкольная верификация» (FSM-20) решена явным разделом с
таблицей аргументов. Verdict-маппинг пре-скрина (FSM-20) исчерпывающий (§3
этого файла).

Первичная сборка гейта заявила «правок FSM-спек не потребовалось» — аудит
фазы это опроверг; точечные правки внесены проходом фиксов аудита P3:

1. `FSM-10`: рёбра машины B переименованы в единый неймспейс процесса
   (`attestation.open/close` → `form.attestation_open/close`, конформанс
   паттерна §2/§5); добавлен `AC-7` (отказ Guard `form.return_to_regular`) —
   обязательное покрытие §3.8 паттерна; отметки чек-листа 2/11 приведены к
   факту (были ложные ✅).
2. `FSM-21`: рёбра машины appeal переименованы в единый неймспейс
   (`appeal.*` → `sanctions.appeal_*`, конформанс §2/§5, эталон FSM-03);
   отметка чек-листа 2 приведена к факту.
3. `FSM-02` §4: Action `transfer.complete` доукомплектован явным закрытием
   открытого эпизода `idt_enrollment_leaves` (устранено расхождение Action ↔
   собственный edge-case 8; требование `FSM-08` §7 №1 выполнено, указатели в
   FSM-08 актуализированы).
4. `FSM-08` §4: ребро `leave.return` разведено по инварианту §5 паттерна
   (двигало обе машины сразу — прямое нарушение «синхронизация ТОЛЬКО через
   Action»): теперь `leave.return` — только машина A, Action файрит
   `leave.close_episode` по имени (зеркало пары `grant`/`open_episode`);
   `leave.close_episode` — полноценное by-name ребро машины B, а не
   «алиас для полноты диаграммы». Отметки чек-листа 2/7 FSM-08 приведены
   к факту (были ложные ✅: дубль перехода `open→closed` в таблице,
   рассинхрон mermaid↔таблица). Счёт §1 стр. 8 «5 рёбер» и прежний агрегат «93 ребра»
   после фикса подтверждены пересчётом: все 5 рёбер `leave` — реальные,
   фантомного ребра нет (off-by-one существовал только при трактовке
   `close_episode` как несамостоятельного).

Содержательные решения (топология/Guard/Policy) не пересматривались —
только доукомплектование по формату и синхронизация Action.

## 6. Валидационный след

- `ls root/10_design/processes/FSM-*.md | wc -l` = 14 (совпадает с числом
  строк §1).
- Все 16 кандидатов `findings/P1-synthesis-inputs.md` имеют строку в §2.
- Строк третьего вердикта (содержательная дыра, требующая эскалации) — 0 в §1.
- §4 (Delta-candidates для P6) присутствует, не пуст.
- Маркеров-заглушек незакрытых вопросов — 0 по всей `root/10_design/processes/`
  (проверено на момент сборки, включая этот файл).
- Во всех 14 FSM ≥3 AC (см. §1, колонка AC); сумма колонки AC = 76.
- Slug'и заголовков §4 сверены с полем `process:` frontmatter каждой FSM-спеки
  (`class_transfer`/`club`/`sanctions` — исправлены фиксом аудита P3).
