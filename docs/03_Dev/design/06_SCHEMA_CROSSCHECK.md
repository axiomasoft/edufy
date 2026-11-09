---
tags: [edufy, design, schema-crosscheck]
created: 2026-07-08
status: design
moved-from: plans/EDUFY-2/root/10_design/06_SCHEMA_CROSSCHECK.md
---

# 06_SCHEMA_CROSSCHECK — Кросс-ревью полноты схемы v2 (P4.3)

> Свод P4.3. Авторинг: Sonnet (роутинг D21, opus/high по plan.md §3 — верификация
> по жёсткому ТЗ `phases/P4.md` P4.3, решения не принимались). Источники:
> [[02_DATA_MODEL]] v2 (после P4.1+P4.2), [[05_CAPABILITY_MAP]] §1–§15+§17.3,
> [[04_ACCESS_MODEL]]. Решения проходов P3/консолидации P4.1/P4.2 НЕ
> пересматриваются — сверка находит дыры, не переделывает содержимое.

## M1 — Capability (Must/Should) × опора в схеме v2

Только строки MoSCoW=Must/Should из карты §1–§13 (Could/Won't-now/deferred —
см. §15 карты «на вырост», не входят в гейт покрытия). 67 строк.

### M1 (org)

| Capability | MoSCoW | Опора (таблица/колонка) | Покрыто |
|:--|:--|:--|:--|
| Здания/кабинеты школы | Must | `org_buildings`, `org_rooms` §3.1 | ✅ |
| Классы, годы/периоды, календарь | Must | `org_classes` (as-is), `org_academic_years`/`org_terms`/`org_calendar_days` §3.1 | ✅ |
| Классный руководитель | Must | `org_classes.homeroom_staff_id` §2 | ✅ |
| Учебная нагрузка предмет×класс | Must | `idt_class_subjects.hours_per_week` §2 (v1) | ✅ |
| Подгруппы класса | Should | `org_class_groups`/`org_class_group_members` §3.1 | ✅ |
| Перенос учебного дня | Must | `org_calendar_days.moved_from_weekday` §2 | ✅ |

### M2 (расписание)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| Недельная сетка | Must | `sch_timetable_entries` §3.2 | ✅ |
| Разовая замена/временная передача | Must | `sch_lesson_changes` §3.2 | ✅ |
| Перенос урока (2 даты) | Must | `sch_lesson_changes.moved_to_date` §2 | ✅ |
| Материализация сетка→`jrn_class_sessions` | Must | `jrn_class_sessions` §3.3, инв. 15 | ✅ |
| Вторая смена | Must | множественные `sch_bell_schedules` на школу §3.2 | ✅ |
| Совмещённая лекция | Should | `sch.room_overlap_check_mode` set_ + инв. 14 (group_id-исключение) | ✅ |
| Экзаменационный период (MVP — точечный `added`) | Should (MVP-срез) | `sch_lesson_changes(change_type=added)` §3.2; полная сетка — §15 карты #3 «на вырост» | ✅ (частично — осознанно) |

### M3 (журнал/ДЗ)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| Текущая оценка с урока | Must | `jrn_marks(mark_kind=current)` §3.3 | ✅ |
| ДЗ полный поток | Must | `jrn_submissions` + `ai_tasks` + `jrn_marks` §3.3/§3.10 | ✅ |
| Пересдача | Must | `jrn_submissions.attempt` + `jrn.retake_counting_rule` §3.3/§3.12 | ✅ |
| Коррекция ошибочной оценки | Must | `jrn_marks.corrects_mark_id` §2, инв. 19 | ✅ |
| Спор по оценке | Should | `jrn_mark_disputes` §3.3 | ✅ |
| Итоговые (term/year/exam) | Must | `jrn_marks(mark_kind∈{term,year,exam})` + `jrn.term_calculation_weighting`/`jrn.year_calculation_method`/`jrn.exam_weight_in_year` §3.3/§3.12 | ✅ |
| Посещаемость | Must | `jrn_attendance` §3.3 | ✅ |
| Поведение (замечание) | Should | `jrn_behavior_notes` §3.3 | ✅ |
| OneRoster Gradebook-экспорт | Should | §7 маппинг (`jrn_marks`→LineItem+Result) — экспортный контракт, не новая сущность | ✅ |

### M4 (мессенджер/модерация)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| 1:1 учитель↔родитель | Must | `msg_conversations(kind=direct)` + `msg_policies` §3.4 | ✅ |
| 1:1 ученик↔учитель age-gate | Must | `msg_policies.min_target_age` §2, `msg.teacher_student_dm_min_age_years` §3.12 | ✅ |
| Каналы класса/предмета | Must | `msg_conversations(kind∈{class,subject})` §3.4 | ✅ |
| Родительский чат класса (opt-in) | Should | `msg.parent_to_parent_enabled` §3.12 (DP-04 D-3 seed) | ✅ |
| AI-prescreen модерации | Must | `msg_messages.moderation_status` + `mod_reports` §3.4/§3.5, инв. 25/26 | ✅ |
| Кризис-детекция в переписке | Must | `ai_crisis_events(source_type/source_id)` §2, инв. 27 | ✅ |
| Приглашение родителя без аккаунта | Must | `idt_parent_links` (as-is) + `users` — процесс инвайта реализационный, не новая сущность | ✅ |
| Платформенный запрет DM взрослый↔чужой ребёнок | Must | `msg_policies` (as-is инвариант 3 фундамента) + [[04_ACCESS_MODEL]] §0 | ✅ |

### M5 (соцсеть)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| Сообщества класс/школа авто-создание | Must | `soc_communities` §3.6 | ✅ |
| Пост ученика с premoderation | Must | `soc_posts` + `mod_reports`, инв. 34 | ✅ |
| Достижения (`about_student_id`) | Should | `soc_posts.about_student_id` §2 | ✅ |
| Официальная новость школы | Must | `soc_posts.author_id` nullable §3.6, инв. 33 | ✅ |
| Переток закрытое→публичное consent-гейт | Must | `soc_posts.depicted_student_ids`/`source_post_id` §2, инв. 4/31 | ✅ |
| Архивация выпускных class-community | Must | `soc_communities.is_active` + `soc.graduation_archive_mode` §3.12, инв. 35 | ✅ |

### M6 (витрина)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| Сайт школы, новости из `soc_posts(public_page)` | Must | `pub_sites`/`pub_pages` §3.7 | ✅ |
| Заявка с витрины (лидген) | Must | `pub_enrollment_requests` §3.7 + `ntf_preferences(category=enrollment)` | ✅ |
| Кастомный домен/тема | Should | `pub_sites.custom_domain`/`theme` §3.7 | ✅ |
| AI-черновик новости (`school_copilot`) | Should | `soc_posts.ai_task_id` + `ai_agents(code=school_copilot)` §3.6/§3.10 | ✅ |

### M7 (репетиторство as-is)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| AI-репетитор (голос+VLM) | Must | as-is `ai_sessions`/`ai_vlm_results`/`lsn_lessons` | ✅ |
| Живая практика (`lsn_tasks`) | Must | as-is `lsn_tasks` | ✅ |
| Кризис-детекция репетиторского контура | Must | as-is `ai_crisis_events` (DP-06 §0 — отдельный контур от `ai_tasks`) | ✅ |
| Встраивание AI-репетитора в школьный контур | Should | as-is + P4/P5 (интеграционная сверка вне периметра DP — сознательно отложено, не дыра) | ✅ (осознанный вырост) |

### M8 (AI-агенты)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| Реестр агентов + `ai_tasks` lifecycle | Must | `ai_agents`/`ai_tasks` §3.10 | ✅ |
| Выжимка занятия | Should | `ai_lesson_summaries` + `ai.summary_publication`/`ai.summary_review_window_hours` §3.10/§3.12 | ✅ |
| Диктовка отчёта | Should | `tch_reports` + `ai_tasks.external_session_id` §3.10/§2 (риск таймлайна Loqum — не схемная дыра) | ✅ |
| Рекомендации обучения (premium) | Should | `ai_recommendations` §3.10 | ✅ |

### M9 (аналитика)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| `parent_dashboards` (M7-паттерн) | Must | as-is `parent_dashboards` | ✅ |
| `jrn_parent_digest` | Should | `jrn_parent_digest` §3.13 | ✅ |
| `jrn_school_analytics_daily` | Should | `jrn_school_analytics_daily` §3.13 | ✅ |
| Knowledge map | Must | as-is `idt_knowledge_map` | ✅ |

### M10 (биллинг)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| Подписки/фичи as-is | Must | as-is `plans`/`features`/`subscriptions` | ✅ |
| AI-кредиты ledger | Must | `bil_credit_accounts`/`bil_credit_entries` §3.11 | ✅ |
| Мягкая резервация при гейте | Must | `bil_credit_accounts.balance` + `ai_tasks(status)`-запрос, инв. 48 (сервисная логика, не отдельная колонка) | ✅ |
| Reset/rollover грантов | Must | `bil_credit_entries(entry_type∈{plan_grant,expiry})` + `billing.grant_rollover` §3.11/§3.12 | ✅ |
| Постоплата (44/223-ФЗ) | Should | `bil_invoices(status)` + `billing.postpaid_invoicing`/`billing.overdue_policy` | ✅ |
| Авто-докупка | Should | `bil_credit_accounts.auto_topup` jsonb §3.11 | ✅ |
| Entitlements ручные (ось C) | Must | as-is `features`/`feature_subscribables` | ✅ |
| Реконсиляция трёх учётов | Must | инв. 53 (сервисная сверка ledger×`feature_usages`×`ai_tasks.credit_entry_id`) | ✅ |

### M11 (библиотека as-is)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| Учебники/оцифровка/эмбеддинги | Must | as-is `lib_*` | ✅ |

### M0 (identity/settings)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| Регистрация семьи B2C без школы | Must | as-is `idt_*` (`school_id` nullable паттерн) | ✅ |
| Онбординг школы | Must | as-is `idt_school_staff`/`org_schools` | ✅ |
| Членство в классе (FSM close+open) | Must | `idt_student_enrollments` + `school_id` §2, инв. 9 | ✅ |
| Согласия append-only | Must | `idt_consents.school_id` §2 + ConsentType §4 | ✅ |
| Резолвер `set_` | Must | `set_definitions`/`set_values` §3.12 + §0 конвенция | ✅ |
| Слияние дублей аккаунтов | Should | `users.merged_into_id`/`merged_at` §2, инв. 12 | ✅ |

### M12 (сквозные контуры)

| Capability | MoSCoW | Опора | Покрыто |
|:--|:--|:--|:--|
| Уведомления по категориям + дайджест | Must | `notifications`/`ntf_preferences` §3.9 | ✅ |
| Crisis-уведомление (недоотключаемо) | Must | `ntf_preferences(category=crisis)`, инв. 54 | ✅ |
| Файлы: скан/visibility/investigation hold | Must | `att_files` §3.8 + `att.investigation_hold_days` | ✅ |
| Право на забвение (erasure) | Must | §0 tombstone-принцип + инв. 55/57; **значения** `privacy.*_retention_*` — отложены юристу (не дыра покрытия, см. §14 карты) | ✅ (механизм есть, значение открыто — осознанно) |
| Каскадная матрица «событие × контур» | Must | §0 (ссылка) + инв. 55; сама матрица живёт в DP-08 §2.3 (внешняя ссылка, не дублируется в v2) | ✅ |

**M1 итог: 67/67 Must/Should-capability имеют опору. Дыр не найдено.**

## M2 — `set_`-ключ × потребитель-capability

Все 57 ключей seed-реестра §3.12 v2 (12 v1 + 45 новых P4.1). Формат:
ключ → capability-потребитель (модуль).

| # | Ключ | Потребитель | Статус |
|:-:|:--|:--|:--|
| 1 | ai.summary_publication | Выжимка занятия (M8) | есть |
| 2 | ai.homework_check_mode | ДЗ полный поток (M3) | есть |
| 3 | ai.recommendation_frequency | Рекомендации обучения (M8) | есть |
| 4 | ai.report_dictation_enabled | Диктовка отчёта (M8) | есть |
| 5 | ai.task_running_timeout_minutes | Реестр агентов/`ai_tasks` lifecycle (M8, инв. 43) | есть |
| 6 | ai.summary_review_window_hours | Выжимка занятия, companion (M8) | есть |
| 7 | ai.crisis_escalation_sla_minutes | Кризис-детекция в переписке (M4, инв. 27) | есть |
| 8 | jrn.behavior_note_parent_visible_default | Поведение (M3) | есть |
| 9 | jrn.parent_sees_marks_delay_hours | Текущая оценка/Итоговые (M3, видимость родителю) | есть |
| 10 | jrn.grade_rounding_mode | Итоговые term/year (M3) | есть |
| 11 | jrn.term_calculation_weighting | Итоговые term/year (M3) | есть |
| 12 | jrn.pass_fail_term_rule | Итоговые (M3) | есть |
| 13 | jrn.year_calculation_method | Итоговые (M3) | есть |
| 14 | jrn.exam_weight_in_year | Итоговые (M3) | есть |
| 15 | jrn.term_mark_finalization_mode | Итоговые (M3, инв. 21) | есть |
| 16 | jrn.retake_counting_rule | Пересдача (M3) | есть |
| 17 | jrn.excused_absence_requires_proof | Посещаемость (M3) | есть |
| 18 | jrn.parent_sees_behavior_delay_hours | Поведение (M3) | есть |
| 19 | jrn.dispute_hides_mark_pending_review | Спор по оценке (M3) | есть |
| 20 | msg.student_dm_enabled | [[04_ACCESS_MODEL]] §3 строка 1 (ученик↔ученик) — нет отдельной строки в карте capability, только в матрице доступа | тонкая связь (см. находка F-1) |
| 21 | msg.parent_teacher_hours | 1:1 учитель↔родитель (M4) | есть |
| 22 | msg.parent_teacher_hours_enforcement | 1:1 учитель↔родитель (M4) | есть |
| 23 | msg.teacher_student_dm_min_age_years | 1:1 ученик↔учитель age-gate (M4) | есть |
| 24 | msg.parent_to_parent_enabled | Родительский чат класса opt-in (M4) | есть |
| 25 | msg.parent_visibility_of_child_dm | Parent-visibility (M4, Could) | есть |
| 26 | msg.pending_review_hides_content | AI-prescreen (M4, инв. 26) | есть |
| 27 | mod.ai_prescreen_thresholds | AI-prescreen (M4) + Пост ученика premoderation (M5) | есть |
| 28 | soc.student_posting | Пост ученика premoderation (M5) | есть |
| 29 | soc.ai_moderation_enabled | Пост ученика premoderation (M5) | есть |
| 30 | soc.achievement_publish_role | Достижения (M5) | есть |
| 31 | soc.showcase_promotion_role | Переток закрытое→публичное (M5) | есть |
| 32 | soc.student_created_communities_enabled | Студент-инициированные клубы (M5, Won't-now, default off) | есть |
| 33 | soc.club_default_join_policy | Клубы/кружки (M5, Could) | есть |
| 34 | soc.graduation_archive_mode | Архивация выпускных (M5) | есть |
| 35 | pub.site_enabled | Сайт школы (M6) | есть |
| 36 | ntf.digest_mode | Уведомления+дайджест (M12) | есть |
| 37 | ntf.digest_send_hour | Уведомления+дайджест (M12) | есть |
| 38 | att.investigation_hold_days | Файлы (M12) | есть |
| 39 | privacy.msg_retention_days | Право на забвение (M12) — значение отложено юристу | есть (значение открыто, не покрытие) |
| 40 | privacy.soc_retention_days | Право на забвение (M12) — значение отложено юристу | есть (значение открыто) |
| 41 | privacy.crisis_event_retention_years | Кризис-детекция retention (M4/M12) — значение отложено юристу | есть (значение открыто) |
| 42 | idt.child_account_creation_mode | Онбординг школы (M0) | есть |
| 43 | idt.enrollment_auto_close_on_archive | Членство в классе FSM (M0) | есть |
| 44 | idt.staff_termination_unassigns_subjects | Онбординг школы / управление нагрузкой (M0/M1) — нет отдельной строки в карте | тонкая связь (см. F-1) |
| 45 | sch.absence_short_term_threshold_days | Разовая замена (M2) | есть |
| 46 | sch.room_overlap_check_mode | Совмещённая лекция (M2) | есть |
| 47 | sch.week_parity_rule | Недельная сетка (M2) | есть |
| 48 | sch.materialization_horizon_days | Материализация сетка→jrn_class_sessions (M2) | есть |
| 49 | sch.substitute_notice_highlight_hours | Разовая замена (M2, UI-деталь) | есть |
| 50 | billing.grant_rollover | Reset/rollover грантов (M10) | есть |
| 51 | billing.purchased_expiry_months | AI-кредиты ledger (M10) | есть |
| 52 | billing.overdraft_buffer_credits | Мягкая резервация при гейте (M10, инв. 48) | есть |
| 53 | billing.plan_change_grant_mode | Reset/rollover грантов (M10) | есть |
| 54 | billing.burn_alert_thresholds | AI-кредиты ledger / Уведомления (M10/M12) | есть |
| 55 | billing.postpaid_invoicing | Постоплата (M10) | есть |
| 56 | billing.overdue_policy | Постоплата (M10) | есть |
| 57 | billing.auto_topup_allowed | Авто-докупка (M10) | есть |

**M2 итог: 57/57 ключей с потребителем. 0 бесхозных.** 2 ключа (#20, #44) имеют
только тонкую связь через [[04_ACCESS_MODEL]] или общее обоснование модуля, а не
отдельную строку `05_CAPABILITY_MAP` — зафиксировано находкой F-1 (не блокер:
capability-карта агрегирует «1:1 переписки» одной строкой на пару ролей, не
детализирует по каждому регулирующему ключу).

## M3 — Инвариант 1–58 × тест-план

Группировка по сериям (as-is 1–8, DP-01 9–12, …), тест-план — что проверяем и
на каком уровне (unit/сервис/интеграция).

**As-is фундамент (1–8):**

| # | Что проверяем | Уровень |
|:-:|:--|:--|
| 1 | Попытка `jrn_marks.source=ai_confirmed` без `ai_tasks.status=confirmed` — отклонена сервисом | unit (сервис оценок) |
| 2 | Сумма `bil_credit_entries.delta` по account == `bil_credit_accounts.balance`; последняя `balance_after` совпадает | интеграция (reconciliation job) |
| 3 | Создание `msg_conversations`/добавление participant для запрещённой пары ролей отклонено ДО отправки сообщения | unit (сервис переписки) |
| 4 | Promotion `soc_posts→published` с `depicted_student_ids`/`about_student_id` без `media_publication` — блокируется | unit (сервис публикации) |
| 5 | `ai_tasks.confirm_required=true` не даёт домен-действию исполниться до `confirmed` | unit (сервис ai_tasks) |
| 6 | Ровно одна `consume`-запись на `ai_tasks(completed, credits_cost>0)` | интеграция (partial unique index + billing job) |
| 7 | Query-скоуп любой школьной таблицы фильтрует по `school_id` (глобальный scope-тест) | unit (per-модель тест tenancy-скоупа) |
| 8 | Запись `set_values` вне `constraints` отклоняется; резолвер не ослабляет `platform_minimum` при заданном ключе | unit (сервис настроек) |

**DP-01 — identity/settings (9–12):**

| # | Что проверяем | Уровень |
|:-:|:--|:--|
| 9 | UPDATE `idt_student_enrollments.class_id` на существующей строке отклонён; перевод = close+open | unit |
| 10 | Чтение «текущего» consent — строка с max `(granted_at, seq)` в группе | unit |
| 11 | Инв. 8 применяется только при заданном `constraints.platform_minimum` | unit |
| 12 | Чтение через `merged_into_id` резолвит canonical user; запись новых `*_id` дублирующего аккаунта отклонена | unit + интеграция (кросс-доменный тест на 2–3 затронутых таблицах) |

**DP-02 — org/schedule (13–18):**

| # | Что проверяем | Уровень |
|:-:|:--|:--|
| 13 | Пересечение `sch_timetable_entries` одного эффективного teacher_id по слоту отклонено | unit (валидатор расписания) |
| 14 | Пересечение слота класса отклонено, КРОМЕ разных `group_id` подгрупп | unit |
| 15 | Материализация не перезаписывает `jrn_class_sessions.status ≠ planned` | интеграция (job материализации) |
| 16 | `holiday`/`vacation` — нет строк `jrn_class_sessions`; `cancelled` в рабочий день — строка со `status=cancelled` создаётся | интеграция |
| 17 | `study_moved` без `moved_from_weekday` отклонён при записи | unit |
| 18 | Запись `valid_from` в прошлое (school timezone) отклонена | unit |

**DP-03 — журнал (19–24):**

| # | Что проверяем | Уровень |
|:-:|:--|:--|
| 19 | Коррекция создаёт новую строку с `corrects_mark_id`; UPDATE/DELETE исходной запрещены на уровне сервиса | unit |
| 20 | `ai_confirmed`-оценка + переход `submissions→returned` — атомарны, `ai_tasks.status=confirmed` проверен до INSERT | интеграция (транзакционный тест) |
| 21 | `term/year/exam` не создаются автономно, только явное действие человека | unit |
| 22 | Расчёт ветвится по `scale_type`; `letter/custom` без config — блокируется с явной ошибкой | unit |
| 23 | Term/year-расчёт агрегирует по всем активным `class_subject_id` периода (история enrollments) | интеграция (сценарий перевода в середине периода) |
| 24 | Новые оценки задним числом не пересчитывают финализированный term/year автоматически | unit |

**DP-04 — мессенджер/модерация (25–30):**

| # | Что проверяем | Уровень |
|:-:|:--|:--|
| 25 | Каждое `msg_messages` проходит sync prescreen до INSERT, `moderation_status` установлен немедленно | интеграция (мок AI-агента) |
| 26 | Verdict `queue_to_human`/`hard_block` атомарно создаёт `mod_reports` в одной транзакции с сообщением | интеграция |
| 27 | Уведомление о `ai_crisis_events` инициировано в пределах `ai.crisis_escalation_sla_minutes` | интеграция (таймер-тест) |
| 28 | `min_target_age` проверяется по возрасту цели до `write`; floor 10 лет не понижаем | unit |
| 29 | `deleted_at` (tombstone) и `moderation_status=hidden` — независимые поля, тест обоих путей раздельно | unit |
| 30 | Participant-родитель добавляется только после подтверждённого `idt_parent_links` | unit |

**DP-05 — соцсеть/витрина (31–38):**

| # | Что проверяем | Уровень |
|:-:|:--|:--|
| 31 | (=инв.4) enforcement в момент `status→published` внутри `visibility=public` | unit |
| 32 | `about_student_id` заполняется только при активном/историческом enrollment в той же школе | unit |
| 33 | `author_id=NULL` допустим только в `kind∈{school,public_page}` и только admin/director/methodist | unit |
| 34 | Sync prescreen резолвит `moderation_status` до `draft→{pending,published}`; verdict форсит `pending`+`mod_reports` | интеграция |
| 35 | `soc_communities(kind=class)` архивируется не раньше конца `academic_year`, никогда не удаляется физически | unit |
| 36 | Promotion всегда создаёт `status=pending`, независимо от verdict | unit |
| 37 | Членство несовершеннолетнего в `club/subject` требует активного `social_participation` consent | unit |
| 38 | Скрытие поста скрывает связанные `soc_reactions`/`soc_comments` (наследование статуса) | интеграция |

**DP-06 — AI-агенты (39–45):**

| # | Что проверяем | Уровень |
|:-:|:--|:--|
| 39 | Кризис-детекция никогда проходит через `awaiting_confirmation`; либо нет `ai_tasks`, либо `confirm_required=false` атомарно с `ai_crisis_events` | интеграция |
| 40 | Частичный уникальный индекс блокирует второй нетерминальный `ai_tasks` на тот же subject; повторный запрос возвращает существующий | интеграция (гонка, concurrency-тест) |
| 41 | `consume` в той же транзакции, что `→completed`; `failed/cancelled/rejected` не создают `consume`; retry — новая строка | интеграция |
| 42 | Для `autonomy=confirm` домен-действие атомарно с `awaiting_confirmation→confirmed`; `confirmed→completed`+списание — одна операция | интеграция |
| 43 | `running` дольше таймаута → `failed(timeout)`; `awaiting_confirmation` без TTL | unit (sweep job) |
| 44 | Отзыв/удаление subject при нетерминальном task → `cancelled` без списания | интеграция |
| 45 | Публикация premium-контента перепроверяет entitlement В МОМЕНТ публикации | unit |

**DP-07 — биллинг/кредиты (46–53):**

| # | Что проверяем | Уровень |
|:-:|:--|:--|
| 46 | Ровно одна `consume` на `ai_tasks`; `reference` обязателен и указывает на `ai_tasks` | интеграция (partial unique index) |
| 47 | Остаток гранта = `max(0, грант−Σ|consume|)`; `grant_rollover=none` сгорает только грант, не покупки | unit (числовой тест T-1..T-6 DP-07) |
| 48 | Гейт создания `ai_tasks`: `estimate ≤ balance+overdraft−Σestimate(нетерминальных)`; уже созданные доводятся всегда | unit |
| 49 | Reset идемпотентен по `(account, period_key)`; `expiry`→`plan_grant`→`feature_usages` reset — одна транзакция | интеграция |
| 50 | `unit_price=0` для `ai_credits`; auto-billed overage не существует | unit |
| 51 | `purchase` при `issued` только при `postpaid_invoicing=on`; `overdue` не отзывает выданное | unit |
| 52 | `adjustment`/`refund` только платформенной ролью, обязательны `comment`+`reference`+`audit_log` | unit |
| 53 | Реконсиляция односторонняя (ledger — истина); разрыв `balance_after` — SEV, не автопочинка | интеграция (реконсиляционный job, уравнения A/B/C DP-07) |

**DP-08 — сквозные контуры (54–58):**

| # | Что проверяем | Уровень |
|:-:|:--|:--|
| 54 | `category=crisis` — минимум `inapp` недоотключаем, не подчиняется `digest_mode` | unit |
| 55 | Отзыв/санкция/erasure не мутируют существующие строки автоматически | unit + интеграция (каскадная матрица DP-08 §2.3) |
| 56 | Вложение к финализированной `jrn_marks`/`jrn_submissions` не подлежит purge независимо от возраста | unit |
| 57 | Purge — единственный писатель `expires_at`; guard-условия проверяются в той же операции | интеграция |
| 58 | `delivered_in_digest=true` — только batch-job дайджеста, не синхронно | unit |

**M3 итог: 58/58 инвариантов с тест-планом. Разрывов в нумерации нет.**

## M4 — Таблица v2 × ≥1 capability

56 строк (16 additive-модифицированных §2 + 40 новых-только-в-§3, без
дублей — таблицы, задетые и §2, и §3, считаются один раз в §2-блоке).

### Additive-модифицированные/as-is (§2, 16)

| Таблица | Capability-потребитель | Вердикт |
|:--|:--|:--|
| org_schools | Здания/кабинеты (M1) + Сайт школы (M6, tenancy root) | потребитель есть |
| org_classes | Классы (M1) | потребитель есть |
| lsn_assignments | ДЗ полный поток (M3) | потребитель есть |
| users | Идентичность всех актёров (M0) | потребитель есть |
| idt_class_subjects | Учебная нагрузка (M1) + ai.homework_check_mode scope (M3/M8) | потребитель есть |
| idt_consents | Согласия append-only (M0) | потребитель есть |
| idt_student_enrollments | Членство в классе FSM (M0) | потребитель есть |
| org_calendar_days | Перенос учебного дня (M1) | потребитель есть |
| sch_lesson_changes | Перенос урока / Разовая замена (M2) | потребитель есть |
| jrn_marks | Текущая оценка / Коррекция / Итоговые (M3) | потребитель есть |
| ai_crisis_events | Кризис-детекция (M4/M7) | потребитель есть |
| msg_policies | 1:1-переписки платформенный минимум (M4) | потребитель есть |
| soc_posts | Пост ученика / Достижения / Переток (M5) | потребитель есть |
| ai_tasks | Реестр агентов lifecycle (M8) | потребитель есть |
| bil_credit_entries | AI-кредиты ledger (M10) | потребитель есть |
| notifications | Уведомления (M12) | потребитель есть |

### Новые таблицы §3 (40)

| Таблица | Capability-потребитель | Вердикт |
|:--|:--|:--|
| org_buildings | Здания (M1) | потребитель есть |
| org_rooms | Кабинеты (M1) + закреплённый кабинет (M2) | потребитель есть |
| org_academic_years | Классы/учебный год (M1) | потребитель есть |
| org_terms | Итоговые term/year (M3) | потребитель есть |
| org_class_groups | Подгруппы класса (M1) | потребитель есть |
| org_class_group_members | Подгруппы класса (M1) | потребитель есть |
| sch_bell_schedules | Недельная сетка / Вторая смена (M2) | потребитель есть |
| sch_periods | Недельная сетка (M2) | потребитель есть |
| sch_timetable_entries | Недельная сетка (M2) | потребитель есть |
| jrn_grade_scales | Итоговые / Текущая оценка, разные шкалы (M3) | потребитель есть |
| jrn_grade_categories | Итоговые, весовые категории (M3) | потребитель есть |
| jrn_class_sessions | Материализация (M2) / все journal-capability (M3) | потребитель есть |
| jrn_attendance | Посещаемость (M3) | потребитель есть |
| jrn_behavior_notes | Поведение (M3) | потребитель есть |
| jrn_submissions | ДЗ полный поток (M3) | потребитель есть |
| jrn_mark_disputes | Спор по оценке (M3) | потребитель есть |
| msg_conversations | Каналы / 1:1 (M4) | потребитель есть |
| msg_conversation_participants | Каналы / 1:1 (M4) | потребитель есть |
| msg_messages | Каналы / 1:1 / AI-prescreen (M4) | потребитель есть |
| mod_reports | AI-prescreen (M4) + Пост-премодерация (M5) | потребитель есть |
| mod_sanctions | Реализационная деталь модерации (жалоба→санкция, DP-04 сценарий) — нет отдельной строки в карте | на вырост: деталь реализации AI-prescreen/Пост-премодерация, не отдельная capability |
| soc_communities | Сообщества (M5) | потребитель есть |
| soc_comments | Реализационная деталь Пост ученика (M5, комментарии) | на вырост: часть Пост-капабилити, не отдельная строка |
| soc_reactions | Реализационная деталь Пост ученика (M5, реакции) | на вырост: часть Пост-капабилити, не отдельная строка |
| pub_sites | Сайт школы (M6) | потребитель есть |
| pub_pages | Сайт школы (M6) | потребитель есть |
| pub_enrollment_requests | Заявка с витрины (M6) | потребитель есть |
| att_files | Файлы (M12) | потребитель есть |
| ntf_preferences | Уведомления (M12) | потребитель есть |
| ai_agents | Реестр агентов (M8) | потребитель есть |
| ai_lesson_summaries | Выжимка занятия (M8) | потребитель есть |
| ai_recommendations | Рекомендации обучения (M8) | потребитель есть |
| tch_reports | Диктовка отчёта (M8) | потребитель есть |
| bil_credit_accounts | AI-кредиты ledger (M10) | потребитель есть |
| bil_invoices | Постоплата (M10) | потребитель есть |
| bil_payments | Постоплата / платежи (M10) | потребитель есть |
| set_definitions | Резолвер `set_` (M0) | потребитель есть |
| set_values | Резолвер `set_` (M0) | потребитель есть |
| jrn_parent_digest | `jrn_parent_digest` capability (M9) | потребитель есть |
| jrn_school_analytics_daily | `jrn_school_analytics_daily` capability (M9) | потребитель есть |

**M4 итог: 56/56 таблиц с потребителем. МЁРТВЫХ таблиц — 0.** 3 таблицы
(`mod_sanctions`, `soc_comments`, `soc_reactions`) — реализационные детали
capability, уже покрытой другой строкой карты (санкции внутри AI-prescreen/
Пост-премодерация, комментарии/реакции внутри Пост ученика) — не отдельные
capability-строки в `05_CAPABILITY_MAP`, не мёртвые сущности (находка F-2,
не блокер).

## Сводный список находок

Все находки — некритичные, ни одна не адресует Must-дыру.

- **F-1 (осознанный на-вырост, не эскалация):** ключи `msg.student_dm_enabled`
  и `idt.staff_termination_unassigns_subjects` (M2-матрица #20, #44) имеют
  потребителя только через [[04_ACCESS_MODEL]] (матрица видимости) или общее
  обоснование модуля, а не отдельную строку `05_CAPABILITY_MAP` — карта
  агрегирует «1:1 переписки»/«онбординг школы» одной строкой на несколько
  регулирующих ключей. Правки не требует — детализация карты до
  ключ-в-ключ не входила в её Scope (P3.9).
- **F-2 (осознанный на-вырост, не эскалация):** таблицы `mod_sanctions`,
  `soc_comments`, `soc_reactions` (M4) — реализационные детали уже покрытой
  capability, не отдельные строки карты. Правки не требует.
- **F-3 (осознанный на-вырост, уже зафиксирован P3/P4.1/карта):**
  экзаменационный период (M2) в MVP закрыт точечным `sch_lesson_changes
  (change_type=added)`; полноценная отдельная сетка — capability-кандидат
  §15 карты #3. Не дыра — MVP-срез явно спроектирован (DP-02 §5.3).
- Три ключа `privacy.*_retention_*` (M2 #39–41) и каскадная матрица (M1,
  M12) — значения/детали отложены юристу — уже задокументированный
  компромисс §14/§17.1 карты, не новая находка.

## Итоговый вердикт

**Must-дыр не найдено.** Счётчики:
- Capabilities (Must/Should) покрыто: **67/67**.
- `set_`-ключей с потребителем: **57/57** (2 — тонкая связь, не орфан, F-1).
- Инвариантов с тест-планом: **58/58**, непрерывная нумерация 1–58 без разрывов.
- Таблиц с потребителем/на-вырост/мёртвых: **56 потребитель / 0 мёртвых** (3
  таблицы — реализационная деталь уже покрытой capability, F-2).

Консолидация P4.1+P4.2 не потеряла и не создала висячих сущностей.
Готово к [[../plan|plan.md]] `/task:plan-audit EDUFY P4` (Fable/xhigh).
