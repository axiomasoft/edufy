# P8 — разведка канона W7 (AI-ядро `ai_`/`tch_`) + внешняя сверка пакетов

> Слой 1 «сырьё» (`plan-protocol` §16). READ-ONLY: канон не правится (D5). Собрано
> 2026-08-07 при детализации фазы P8 (design pass 3/3, заход 1 из 8).
> Источники: `docs/03_Dev/Database_Schema (Edufy).md` (§1 as-is `lsn_`/`ai_`, §2 additive,
> §3.10 `ai_`/`tch_`, §3.11 `bil_`, §3.12 ключи `ai.*`, §4 каталог enum'ов, §5 инварианты
> 20/25–27/39–52/74–102 + enforcement-реестр 74–102, §6 волны, §7 маппинг) ·
> `plans/EDUFY-2/root/10_design/domains/DP-06_ai-agents.md` (целиком) ·
> `.../DP-08_cross-cutting.md` (С-1/С-2, каскадная матрица §2.3) ·
> `.../07_AI_AGENTS_REGISTRY.md` (целиком) · `.../08_AI_AGENT_LAYER.md` (целиком) ·
> `.../19_MODULE_MAP.md` (§1/§2/§3.1/§3.2/§4/§7) ·
> `findings/canon-revision-audit.md` (F-5, F-9, F-47, F-51, F-54, F-56, F-76, F-87, F-90,
> F-92) · `research/01-audit-triage.md` (адресаты находок) · внешняя сверка — §J.

---

## A. Таблицы контура: что канон определяет дословно

### A.1 `ai_agents` (§3.10) — реестр агентов платформы

```
code str(50) unique (homework_check/lesson_summary/report_dictation/recommendations/
                     moderation/crisis/tutor/school_copilot)
name str · description text · autonomy str(10) (auto/confirm/assist)
default_enabled bool · credit_price decimal(12,4)=0 (базовая цена запуска; вариации — в config)
config jsonb (пины моделей, промпт-refs, лимиты) · is_active bool=true · ts
```

Дословная приписка канона: «Включение агента школе — через `features`/`feature_subscribables`
(slug = agent code), **НЕ отдельным механизмом**: биллинг и entitlements as-is.»

### A.2 `ai_tasks` (§3.10) — единый журнал запусков агентов

```
agent_id → ai_agents · agent_code str(50) (денорм) · school_id? → org_schools
initiated_by? → users (NULL = система/расписание) · student_id? → users
uuidMorphs(subject)? (jrn_submissions/lsn_lessons/tch_reports/soc_posts/mod_reports/msg_messages…)
status str(25)=queued (queued/running/awaiting_confirmation/confirmed/rejected/completed/
                       failed/cancelled)
input jsonb · output jsonb? · error text? · confirm_required bool
confirmed_by? → users · confirmed_at ts? · rejected_reason str?
model str(100)? · tokens_in int? · tokens_out int? · latency_ms int?
credits_cost decimal(12,4)=0 · credit_entry_id? → bil_credit_entries
external_session_id str(100)? (DP-06 D-1 — корреляция с Loqum session_id, без FK)
started_at ts? · finished_at ts? · ts
```

Индексы канона: `index(school_id, created_at) · index(agent_id, status) ·
index(subject_type, subject_id)`.
Частичный уникальный индекс (DP-06 D-3, инв. 40):
`unique(agent_code, subject_type, subject_id) WHERE status IN ('queued','running','awaiting_confirmation')`.

Two-phase дословно: «агент с `autonomy=confirm` доводит task до `awaiting_confirmation`
(`output=preview`) → человек `confirmed` → доменное действие исполняется тем же task'ом
(паттерн AgenTools D4/FlexCRM). Списание кредитов — при `completed`.»

### A.3 `ai_lesson_summaries`, `ai_recommendations`, `tch_reports` (§3.10)

```
ai_lesson_summaries: school_id? → org_schools · student_id → users · lesson_id? → lsn_lessons
  · class_session_id? → jrn_class_sessions · audience str(10) (parent/student/teacher)
  · summary text · highlights jsonb? · concerns jsonb? · ai_task_id → ai_tasks
  · visibility_status str(10)=published (draft/published/suppressed — ключ ai.summary_publication)
  · published_at ts? · viewed_at ts? · ts ; index(student_id, created_at)

ai_recommendations: student_id → users · school_id? → org_schools
  · kind str(20) (study_method/focus_topics/methodology_change/aptitude/schedule_adjust)
  · title str · body text · evidence jsonb (refs: knowledge_map/marks/attendance/summaries)
  · confidence float? · period_from date? · period_to date? · ai_task_id → ai_tasks
  · status str(10)=draft (draft/published/archived) · is_premium bool=true
  · published_at ts? · parent_viewed_at ts? · ts ; index(student_id, status)

tch_reports: school_id → org_schools · author_id → users
  · kind str(20) (lesson_report/period_report/incident/parent_meeting/custom)
  · class_id? → org_classes · class_subject_id? → idt_class_subjects
  · period_from date? · period_to date? · source str(10)=manual (manual/dictated)
  · raw_transcript text? · content_json jsonb? · content_text text
  · status str(10)=draft (draft/final) · ai_task_id? → ai_tasks · finalized_at ts? · ts
```

Приписка канона к `tch_reports`: «Диктовка может раскладываться не только сюда: ai_task
`report_dictation` по подтверждении пишет в `jrn_behavior_notes` / `soc_posts` /
`tch_reports` — куда распознан intent.»

### A.4 `ai_crisis_events` — as-is (§1) + ТРИ дельты (§2)

As-is состав (§1): `id uuid · ai_session_id? → ai_sessions · student_id → users ·
detected_at ts · trigger_source str(30) · category str(50) · confidence float? ·
transcript_fragment text? (минимально необходимый фрагмент — data minimization) ·
action_taken str(50) · parent_notified_at ts? · reviewed_by? → users · reviewed_at ts? ·
review_verdict str(30)? · notes text? · ts`.
Частичный индекс as-is: `ai_crisis_events_unreviewed_idx (detected_at) WHERE reviewed_at IS NULL`
— очередь ручного ревью (SLA ≤24 ч).

Три additive-дельты §2, канон требует консолидировать ОДНИМ ALTER:
`source_type str(60)?` + `source_id uuid?` (DP-04 D-1), `ai_task_id? → ai_tasks` (DP-06 D-2),
`source_ref str(40)?` (P4 `18_UGC_MODERATION` DC-1 — строковые id SocKit-контура).

### A.5 Второй (репетиторский) AI-контур — as-is §1, НЕ через `ai_tasks`

`ai_sessions` (метрики сессии: attention_avg, tasks_total/completed, hint_requests,
self_corrections, llm_model/vlm_model/stt_provider), `ai_vlm_results` (покадровый VLM-анализ
тетради: image_hash, recognized_text, hint_type, pedagogy_tag, vlm_confidence, raw_response),
`lsn_lessons`/`lsn_tasks`/`lsn_media`/`lsn_screenshots`/`lsn_events` (высокочастотная
телеметрия, FK-light, BRIN по `ts`).

DP-06 §0 дословно: «платформа СЕГОДНЯ имеет ДВА непересекающихся AI-контура… Слияние контуров
— НЕ в скоупе этого прохода (репетитор — as-is, работает)».

### A.6 `idt_knowledge_map` — person-level карта знаний (as-is §1)

```
student_id → users (cascade) · discipline_id → edu_disciplines (cascade)
topic str(100) · subtopic str(100)? · mastery float=0 · sessions_count int=0
· error_count int=0 · error_patterns jsonb? · last_practiced_at ts? · ts
unique функциональный idt_km_topic_unique (student_id, discipline_id, topic, COALESCE(subtopic,''))
```

Карта модулей приписывает `idt_knowledge_map` модулю `Tutoring`. Инв. 77 квалифицирует её как
person-level AI-артефакт; инв. 80 вносит в периметр изоляции B2C.

---

## B. DP-06 дословно: FSM, вердикты, дельты

### B.1 FSM `ai_tasks.status` (§2.1) — рёбра

```
[*] → queued (сервис создаёт task: agent_code, subject?, confirm_required)
queued → running (воркер забирает, LLM/агент-вызов начат)
queued → cancelled (subject отозван до старта, инв. 44)
running → awaiting_confirmation (confirm_required=true, output=preview записан)
running → completed (confirm_required=false — домен-действие + списание в ОДНОЙ транзакции)
running → failed (провайдер упал / исключение; credits НЕ списаны, инв. 41)
running → cancelled (subject отозван во время running, инв. 44)
running → failed (timeout sweep: ai.task_running_timeout_minutes, инв. 43)
awaiting_confirmation → confirmed (человек: accept as-is ИЛИ override значения)
awaiting_confirmation → rejected (человек отклоняет целиком, rejected_reason)
awaiting_confirmation → cancelled (subject отозван, пока ждёт confirm, инв. 44)
confirmed → completed (домен-действие исполняется + списание credits, инв. 6/41)
терминальные: completed · rejected · failed · cancelled
```

**Вердикт о достаточности 8 статусов — обязательный выход item'а DP-06, вынесен явно.**
Отклонены с обоснованием: `awaiting_input` («`ai_tasks` не моделирует многоходовый диалог…
это зона будущего Scenario Runner AgenTools»; нехватка данных = `failed(error='insufficient_context')`)
и `expired` («зависший `running` → `failed(timeout)`; давно висящий `awaiting_confirmation`
СОЗНАТЕЛЬНО не auto-expire — корректное бизнес-состояние, напоминание через `ntf_`»).

### B.2 Таблица статус × credits × side-effects (§2.4, обязательный выход)

| Статус | Credits | Side-effects | Терминален |
|:--|:--|:--|:-:|
| `queued` | нет | нет | нет |
| `running` | нет | нет (ничего не персистится в домен) | нет |
| `awaiting_confirmation` | нет | `output` записан + зеркалирование preview в domain-поля (`jrn_submissions.ai_*`) — НЕ финальное домен-действие | нет |
| `confirmed` | нет (списание — следующим шагом) | домен-действие атомарно с этим переходом (INSERT в целевую таблицу, `ai_task_id` проставлен) | нет |
| `completed` | ровно одна `consume` (`delta=-credits_cost`), `credit_entry_id` backfilled | домен-действие durable | ДА |
| `rejected` | нет | нет (человек действует мимо AI, `source=manual`) | ДА |
| `failed` | нет | `error` заполнен; retry — НОВЫМ task'ом, не resurrect | ДА |
| `cancelled` | нет | триггер — отзыв subject'а домен-стороной (инв. 44) | ДА |

### B.3 Дельты DP-06 (§3)

| # | Таблица | Изменение | Тип |
|:-:|:--|:--|:--|
| D-1 | `ai_tasks` | `+external_session_id str(100)?` (корреляция с Loqum `session_id`, без FK) | additive nullable |
| D-2 | `ai_crisis_events` | `+ai_task_id? → ai_tasks` — **чисто аудиторская связь, НЕ гейт** | additive nullable |
| D-3 | `ai_tasks` | частичный unique `(agent_code, subject_type, subject_id) WHERE status IN ('queued','running','awaiting_confirmation')` | индекс |
| D-4 | `set_definitions` | `ai.summary_publication` `+draft_review_window`, **дефолт `immediate` → `draft_review_window`**; companion `ai.summary_review_window_hours` | seed |

Прямая приписка §3: «Схема `ai_agents`/`tch_reports`/`ai_recommendations` — делт не требуется…
не новыми колонками (YAGNI)».

### B.4 Открытые вопросы DP-06 §5 (канон оставил открытыми)

1. Должна ли `ai_agents.autonomy` стать school-level `set_`-ключом — «не блокирует MVP,
   пересмотреть, если пилотная школа явно попросит».
2. ESTIMATE стоимости ДО подтверждения (`credits_cost` известен только после LLM-вызова) —
   «продуктовый вопрос, адресат P3.7/UI-реализация».
3. Retry-политика после `failed` (ручная кнопка vs авто-retry N раз) — «адресат реализации».

---

## C. Реестр агентов (07) дословно

Восемь кодов и их автономия:

| Код | Автономия | `confirm_required` | Hard-floor? | Целевая таблица |
|:--|:--|:-:|:-:|:--|
| `homework_check` | confirm (учитель) | true | **ДА** | `jrn_submissions` → `jrn_marks` |
| `lesson_summary` | auto (мягкий гейт `draft_review_window`) | false | нет — configurable-кандидат | `ai_lesson_summaries` |
| `report_dictation` | confirm (two-phase) | true | **ДА** | `subject=NULL` → routed в `tch_reports`/`jrn_behavior_notes`/`soc_posts` |
| `recommendations` | auto-генерация, платная выдача | false | нет — configurable-кандидат | `ai_recommendations` |
| `moderation` | auto (hide) + confirm (санкция) | mixed | **ДА** (закрыто DP-04) | `mod_reports`, `moderation_status` |
| `crisis` | auto-алерт | false, **никогда** `awaiting_confirmation` | **ДА** (fail-open) | `ai_crisis_events` |
| `tutor` | auto (consent-gate) | N/A — вне `ai_tasks` | **ДА** | `ai_sessions`/`ai_vlm_results` |
| `school_copilot` | assist (Q&A) / confirm (черновики) | mixed | нет — configurable-кандидат | ephemeral / `soc_posts` |

**Отрицательный вердикт autonomy-override (§4, дословно):** «`ai_agents.autonomy` **остаётся
полем ПЛАТФОРМЕННОГО реестра**, не school-level `set_`-ключом… для `homework_check`/`moderation`/
`crisis` это уже HARD floor; для остальных пилотные школы пока не запрашивали релаксацию —
решено НЕ превращать это превентивно в настройку (D16 закрывает РЕАЛЬНЫЕ развилки)».
Триггер пересмотра — явный запрос пилотной школы.

Вывод §3 дословно: «юридически значимое доменное действие (оценка в `jrn_marks`, санкция в
`mod_reports`, официальная публикация от имени школы) — **только** через `confirm_required=true`
и атомарный переход `awaiting_confirmation → confirmed`; единственное сознательное исключение —
`crisis`, где строгость реализуется НЕ через подтверждение, а через безусловность auto-алерта».

---

## D. Слой tools (08) дословно

### D.1 Каталог доменных tools (§4) — 9 позиций

| Tool | Агент | side_effect | Capability-грант (панель `api`) | Целевая таблица |
|:--|:--|:--|:--|:--|
| `journal.grade_homework` | `homework_check` | write/confirm | `api.journal.submissions.ai_review` | `jrn_submissions` → `jrn_marks` |
| `lessons.summarize` | `lesson_summary` | draft/none | `api.lessons.summaries.ai_generate` | `ai_lesson_summaries` |
| `reports.dictate` | `report_dictation` | write/confirm | `api.reports.dictate` | `tch_reports`/`jrn_behavior_notes`/`soc_posts` |
| `recommendations.generate` | `recommendations` | draft/none | `api.recommendations.ai_generate` | `ai_recommendations` |
| `moderation.prescreen` | `moderation` (hide) | draft/none | `api.moderation.prescreen` | `moderation_status` |
| `moderation.apply_sanction` | `moderation` (sanction) | write/confirm | `api.moderation.sanction` | `mod_reports` |
| `crisis.alert` | `crisis` | write/none (исключение) | `api.crisis.alert` | `ai_crisis_events` |
| `social.draft_news` | `school_copilot` | draft/confirm | `api.social.posts.ai_draft` | `soc_posts` |
| `copilot.query` | `school_copilot` (Q&A) | read/none | `api.copilot.query` | нет (ephemeral) |

`tutor` — вне каталога (параллельный as-is контур).

### D.2 Агент как субъект доступа (§6) — дословные правила

- Агент НЕ имеет постоянного членства/AzGuard-роли; при каждом вызове tool'а domain-сервис
  резолвит `school_id`/`student_id`/`subject` **из `ai_tasks`-записи**, не из роли.
- Capability — статический грант панели `api` по коду агента, проверяется один раз на тип действия.
- Scope — доменный сервис проверяет принадлежность `subject` заявленной школе/ученику ПЕРЕД
  вызовом LLM/tool'а; AzGuard в этой проверке не участвует (row-level поверх capability).
- «`jrn_marks` физически недоступен агенту напрямую (нет capability в реестре, не «есть, но
  заблокирован») — `journal.grade_homework` пишет только через `confirm→confirmed`-переход».

### D.3 D22-фоллбэк (§5) — построчно, ключевые строки

| # | Сейчас (contract-target) | Позже (AgenTools P2+) |
|:-:|:--|:--|
| 2 | Confirmation Protocol реализован СВОИМ кодом через `ai_tasks` FSM; `confirmation_token`/TTL **не нужны**, пока `ai_tasks.id`+`status` их заменяют | SDK даст `prepare/preview/commit` с токеном/TTL — Edufy **МОЖЕТ** мигрировать (не обязана) |
| 3 | `ai_tasks.status` — самостоятельная FSM; §2 дока — только МАППИНГ словаря | полный переход на чужую FSM **не планируется** |
| 4 | MCP wire-протокол **НЕ используется** — внешнего MCP-клиента нет (YAGNI) | обернуть каталог §4 в MCP-сервер, когда появится потребитель |
| 5 | Scenario Schema **НЕ используется** — все 9 tools однооперационны | ждать Scenario Runner SDK |
| 7 | Edufy — самостоятельный Laravel-код, **БЕЗ отдельного класса-адаптера** («адаптер — архитектурное соглашение, не артефакт») | прямая composer-зависимость на приватный `agentools/php` — замена точечная, FSM/таблицы БД не меняются |
| 8 | Идемпотентность — СВОИМ индексом (D-3), эквивалент AgenTools Idempotency Model | SDK может дать общий idempotency-key формат |

Маппинг FSM (§2): `queued≈CREATED`, `running≈RUNNING`, `awaiting_confirmation≈WAITING_APPROVAL`,
`confirmed≈EXECUTING_TOOL`, `completed≈COMPLETED`, `cancelled≈CANCELLED`;
`rejected` — **прямого эквивалента у AgenTools нет**; `WAITING_INPUT`/`EXPIRED` Edufy
сознательно НЕ использует.

---

## E. Инварианты, относящиеся к контуру (§5 дословно)

**Платформенные (1/5):** 1 — «`jrn_marks` создаёт только человек; `source=ai_confirmed`
требует `ai_task_id`».
**DP-03 (20):** «сервис обязан проверить `ai_tasks.status=confirmed` для указанного
`ai_task_id` ДО INSERT (усиление инв. 1/5 применительно к ДЗ-пайплайну)».
**DP-04 (25–27):** 25 — «каждый `msg_messages` проходит синхронный AI-prescreen (агент
`moderation`) ДО создания строки; verdict определяет `moderation_status` немедленно при INSERT
— baseline-safety не отключается консентом»; 26 — «verdict `queue_to_human`/`hard_block`
АТОМАРНО создаёт `mod_reports` (`reporter_id=NULL`, `ai_task_id`, …) в одной транзакции с
созданием сообщения»; 27 — «кризис-событие — независимая ветка от `moderation_status`…
недоотключаемое уведомление обязано быть инициировано в пределах
`ai.crisis_escalation_sla_minutes` от создания `ai_crisis_events`».

**DP-06 (39–45):** приведены дословно в §B выше (39 fail-open кризиса; 40 один нетерминальный
task на subject; 41 `consume` в той же транзакции, что `completed`, и никогда при
`failed`/`cancelled`/`rejected`, retry — новая строка; 42 домен-действие атомарно с
`awaiting_confirmation → confirmed`; 43 sweep `running` по таймауту, `awaiting_confirmation`
**без TTL**; 44 отзыв subject'а → `cancelled`, каскад инициирует домен-владелец, БД-каскада нет;
45 entitlement перепроверяется В МОМЕНТ публикации, не генерации).

**DP-07 (46/48):** 46 — «ровно одна `consume`-запись на `ai_tasks`… для `entry_type=consume`
поле `reference` ОБЯЗАТЕЛЬНО и указывает на `ai_tasks`»; 48 — «балансовый гейт при СОЗДАНИИ
`ai_tasks`: `estimate ≤ balance + billing.overdraft_buffer_credits − Σ estimate(нетерминальных
задач счёта)` (мягкая резервация вычислением); … отрицательный баланс допустим и блокирует
только новые задачи».

**DP-09/DP-10 (77/78/80):** 77 — «карта знаний (`idt_knowledge_map`) и AI-профиль — person-level;
кросс-школьно виден только агрегат в рамках консентов читающего контекста»; 78 — «платящий
контекст `ai_tasks` — ровно один»; 80 — периметр изоляции включает «`ai_*` с `school_id=NULL`,
`idt_knowledge_map`/`idt_student_profiles`».

**Enforcement-реестр 74–102 (строки, касающиеся контура):**
`78 | инвариант-тест схемы | ai_tasks — ровно одно из полей платящего контекста
(school_id/B2C-держатель) заполнено на строке (schema-тест на XOR)`;
`80 | сервис (80а) + линтер периметра (80б)`;
`77 | сервис | агрегатор карты знаний скоупирует кросс-школьный вывод только суммарным
агрегатом, в рамках консентов читающего контекста`.
**Инварианты 1–73 в enforcement-реестре ОТСУТСТВУЮТ** — это F-77, адресат P0.11.

---

## F. Ключи `set_` категории `ai` (§3.12 дословно)

| key | тип | дефолт | уровни | примечание |
|:--|:--|:--|:--|:--|
| `ai.summary_publication` | enum(`immediate`/`on_request`/`after_teacher_review`/`draft_review_window`) | `draft_review_window` (изменён v1→v2) | school, user(родитель: только сузить) | DP-06 D-4 |
| `ai.homework_check_mode` | enum(`auto_on_submit`/`on_teacher_request`/`off`) | `auto_on_submit` | school, class, **class_subject** | scope расширен DP-03 D-3 |
| `ai.recommendation_frequency` | enum(`weekly`/`monthly`/`on_demand`) | `monthly` | school, user | v1 |
| `ai.report_dictation_enabled` | bool | true | school | v1 |
| `ai.task_running_timeout_minutes` | int (1–120) | 10 | school | DP-06, инв. 43 |
| `ai.summary_review_window_hours` | int (0–24) | 2 | school | DP-06, companion |
| `ai.crisis_escalation_sla_minutes` | int (max 15) | 5 | school (только сужение) | DP-04, инв. 27, потолок 15 мин |
| `mod.ai_prescreen_thresholds` | json | платформенный пресет | school (только ужесточение) | DP-04 |
| `privacy.crisis_event_retention_years` | int (0=бессрочно) | 0 | platform | DP-08 §4.2 — «вероятно ДОЛЬШЕ обычного контента» |

**Отрицательный результат разведки:** ключа retention для `ai_tasks`/payload'ов в реестре
§3.12 НЕТ ни одного (грep `ai_task_retention`/`ai_retention` — 0 совпадений); ключа
autonomy-override НЕТ (см. §C — отрицательный вердикт канона).

---

## G. Волны, отложенные FK, топология (§6 дословно)

```
W7 | ai_ (agents/tasks/summaries/recommendations) + tch_ + partial unique
     ai_tasks(agent_code,subject_type,subject_id) WHERE нетерминален (DP-06 D-3) | зависит от W3 (submissions), W4
W8 | bil_ (credit accounts/entries/invoices/payments) + partial unique consume(reference)
     + plan_grant(period_key) | зависит от W7 (ai_tasks ссылается на credit_entry — FK
     добавляется отдельной миграцией после W8, паттерн as-is add_fk)
W9 | jrn_parent_digest + jrn_school_analytics_daily | FK на ai_lesson_summaries/
     ai_recommendations (W7): jrn_parent_digest.latest_summary_id/latest_recommendation_id
```

Дословно: «Циклическая ссылка `ai_tasks`↔`bil_credit_entries` решается as-is-паттерном
отложенного FK (`add_..._fk_to_...` отдельной миграцией), как ministry↔region.»

---

## H. Карта модулей: владение и рёбра

- `AiCore` (M8): владеет `ai_agents`, `ai_tasks`, `ai_crisis_events`, `tch_*`;
  **ИСКЛЮЧЕНИЕ** — `ai_sessions`/`ai_vlm_results` → `Tutoring` (кандидат слияния §7.4).
  Потребляемые пакеты: **AgenTools**, **Loqum**, **ControLLM**. Зависит от: Platform, Identity, Billing.
- `Tutoring` (M7+M13): владеет `tut_*`, `crs_*`, `lsn_*` (кроме `lsn_assignments` → Journal),
  `ai_sessions`, `ai_vlm_results`, `idt_knowledge_map`. Зависит от: Platform, Identity, Billing,
  Library, **AiCore**.
- DAG (§2): `Platform → Identity → Files → Billing → SchoolOrg → **AiCore** → Library →
  Contingent → Timetable → Moderation → Tutoring → Journal → Social → Clubs → Messenger →
  Marketplace → Showcase → ContentStudio → Analytics → Government → Notifications`.
  **AiCore стоит ЛЕВЕЕ** Journal/Moderation/Social/Tutoring/ContentStudio — рёбра
  `Journal → AiCore`, `Moderation → AiCore`, `Social → AiCore`, `Tutoring → AiCore`,
  `ContentStudio → AiCore` существуют; обратных рёбер НЕТ.
- Правило §3.1 п.2 дословно: «Прямой доступ к таблице чужого модуля… запрещён в обе стороны —
  чтение через фасад/read-model владельца, **запись только владельцем**».
- Owner-модуль пакета (§3.2): AgenTools → `AiCore`; Loqum → `AiCore` (целевой; as-is
  потребляется Tutoring напрямую — «известное отклонение»); ControLLM → `AiCore` («метеринг
  прозрачен, агрегаты читает Billing/Analytics через фасад AiCore»); Tariffler → `Billing`
  («AiCore — гейт кредитов перед запуском `ai_tasks` через фасад Billing»).

---

## I. Находки аудита, приземляющиеся в фазу

| Находка | Сев./верификация | Суть | Директива аудита | Адресат вердикта |
|:--|:--|:--|:--|:--|
| **F-5** | Blocker/CONFIRMED | балансовый гейт инв. 48 — агрегат по нетерминальным задачам, которого негде взять индексом; проверка неатомарна; зависшая `awaiting_confirmation` навсегда замораживает estimate | денормализовать `account_id` в `ai_tasks` + partial index; **резервационная запись**/advisory lock; TTL/эскалация | **P0.5** |
| **F-9** | Major/CONFIRMED | `ai_tasks` — очередь+аудит+биллинг-якорь в одной таблице мессенджерного объёма; sweep `(status, started_at)` не покрыт ни одним индексом; jsonb в строке; retention/партиционирования нет | индекс `(status,started_at)`, **вынести `input`/`output` в payload-таблицу**, **разделить контур prescreen и подтверждаемых задач**, партиционировать по `created_at` | **P0.4** |
| **F-47** | Blocker/PLAUSIBLE | каталог tools назначает целевыми таблицами чужие модули (`jrn_marks`, `mod_reports`, `soc_posts`) | write-фасады `Contracts` владельцев; AiCore публикует событие, INSERT делает владелец | **P0.9** |
| **F-51** | Major/PLAUSIBLE | стык с AgenTools — «архитектурное соглашение, а не артефакт»; класс-адаптер сознательно не заводится | завести `AiCore\Contracts\AgentRunner` как единственную поверхность для доменных tools | **P0.9** |
| **F-54** | Major/CONFIRMED | дублирующий AI-контур обоснован ИСКЛЮЧИТЕЛЬНО as-is-наследием, которого при greenfield нет | слить контуры до первой строки кода (Loqum owner — только AiCore), убрать §7.4 карты | **P0.10** |
| **F-56** | Major/PLAUSIBLE | нет контракта регистрации агента: пять правок в четырёх чужих модулях; autonomy жёстко платформенная | `AgentRegistry::register(AgentDefinition)`; autonomy — ключ `set_` с платформенным минимумом | **P0.9** |
| **F-76** | Major/CONFIRMED | инв. 78 ссылается на несуществующее поле — колонки B2C-держателя у `ai_tasks` нет, XOR невыразим | ввести `credit_account_id → bil_credit_accounts` (NOT NULL при `credits_cost>0`) | **P0.11** |
| **F-90** | Major/CONFIRMED | периметр инв. 80 — закрытый перечень префиксов; `lsn_*`/`parent_dashboards` вне перечня | 80(б) как allowlist источников гос-витрин; внести `lsn_*`/`parent_dashboards` | **P0.12** |
| **F-92** | Major/CONFIRMED | каскадная матрица и erasure не покрывают person-level AI-артефакты (`idt_knowledge_map`, AI-профиль, `ai_recommendations`) | добавить в матрицу §2.3 столбец person-level AI-артефактов | **P0.12** |
| **F-87** | Blocker/PLAUSIBLE | аудит-контур v2 не спроектирован; ни один инвариант не требует логировать ЧТЕНИЕ `crisis_events` | таблица аудита + инвариант read-события по Sensitive-PII | **P0.12** (механизм — P1.4) |

---

## J. Внешняя сверка пакетов (RAG + fs-скан, 2026-08-07)

### J.1 AgenTools — SDK ПОЯВИЛСЯ (канон писался, когда его не было)

`RAG:— (repo-grounded: fs-скан `~/projects/packages/agentools` 2026-08-07)` — факт локального
репозитория, внешней верификации не требует:

- `spec/revisions/` содержит ДВЕ ревизии: `2026-07-draft` (история, «не патчится») и **`2026-08`**
  (12 нормативных документов + `rules.json` + `schema/`, базис — MCP ревизии `2026-07-28` по пину
  `spec/vendor/mcp/2026-07-28/PIN.md`); git-теги `spec-2026-08`, `spec-2026-08-d183-candidate`.
- `php/composer.json`: пакет **`agentools/sdk`**, `type: library`, license **proprietary**,
  `php >=8.3`, зависимости `opis/json-schema`, `symfony/uid`, `mmccook/php-json-canonicalization-scheme`.
- `php/src/` — реальный код: `Action/` (ActionStatus, ActionJournal, ActionReducer, JournalHashChain,
  EventUpcaster), `Confirmation/` (ConfirmationProtocol, ConfirmationToken, GatePolicy, HmacTokenSigner,
  ProposalState), `Idempotency/` (IdempotencyKey, DeduplicationStore, ArgumentsFingerprint),
  `Effects/`, `Scenario/` (ScenarioRunner, ExpressionEvaluator), `Tool/` (ToolDescriptor,
  DescriptorDigest/Drift), `Contracts/` (LlmPort, ToolPort, TokenSigner, CommitAuthorizer),
  `Schema/`, `Identity/`, `Error/`.
- `AgenTools\Action\ActionStatus` — **10 значений**: `created`, `running`, `awaiting_confirmation`,
  **`applying`**, **`reconciliation_required`**, `completed`, `rejected`, **`expired`**, `failed`,
  `cancelled`.
- Статус плана донора: `handoff.md` — «HANDOFF — 2026-08-05 — after P6.9», Next — ручная
  ремедиация P6.5; **P6.9 не может закрыть фазовый gate** (недостают golden-negative fixtures).
  **Версионного тега PHP-пакета нет** — только `spec-*`; на packagist пакет отсутствует (license
  proprietary, репо приватное).

**Что это значит для канона:** утверждение `08_AI_AGENT_LAYER.md` §0 «AgenTools P0 не начат,
только P0.1 закрыт» (2026-07-08) **устарело**. Триггер строки 7 §5 фоллбэка («позже — прямая
composer-зависимость после AgenTools P2») формально наступил; при этом строка 2 того же §5
говорит «Edufy **МОЖЕТ** мигрировать, не обязана».

**Расхождения SDK ↔ канон Edufy (фактические, не гипотетические):**
1. `ActionStatus` несёт `expired` — канон Edufy отверг `expired` явным вердиктом (DP-06 §2.1,
   инв. 43: «`awaiting_confirmation` НЕ имеют TTL и НЕ авто-истекают»). `ConfirmationToken` SDK
   несёт TTL-семантику (`ProposalState::Expired`).
2. `ActionStatus` несёт `applying` и `reconciliation_required` — у Edufy соответствующих
   состояний нет (домен-действие атомарно с `confirmed`, инв. 42).
3. У Edufy есть `rejected`, у AgenTools Lifecycle прямого эквивалента нет (зафиксировано самим
   каноном, `08_AI_AGENT_LAYER` §2).
4. SDK нормирован поверх MCP-пина `2026-07-28`; у Edufy MCP-потребителя нет (канон §5 п.4, YAGNI).

### J.2 Loqum — репозиторий есть, контур голосовой

`RAG:— (repo-grounded: fs-скан `~/projects/packages/loqum` 2026-08-07)`: монорепо (pnpm,
`apps/`, `packages/`, `infra/`, Python + LiveKit Agents по радару). PHP-SDK для Laravel в
дереве не обнаружен. Предмет фазы **P14** (D32), в P8 — только контракт-порт.

### J.3 ControLLM и Tariffler — кода НЕТ

`RAG:— (repo-grounded: `ls ~/projects/packages/` 2026-08-07 — каталогов `controllm`/`tariffler`
нет; `Ecosystem_Tech_Radar.md`:117/118/143/145 — оба числятся **build-new**, планы
«design-complete»)`. То есть на момент фазы:
- **метеринг ControLLM** — пакета не существует (класс прецедента D21 `statecraft`);
- **Tariffler (entitlement/квоты)** — пакета не существует, а as-is-контур
  `revoltify/subscriptionify` снят greenfield'ом (D19), его таблицы `plans`/`subscriptions`/
  `features` в целевой схеме **не значатся**.

### J.4 LLM-клиент: радар расходится с фактом

Радар (`Ecosystem_Tech_Radar.md`:116, директива владельца 2026-07-10): «`Prism PHP` = LLM-клиент,
**обязательный нижний слой** и точка метеринга ControLLM (`laravel/ai` сам зависит от Prism)».

`RAG:✅ 2026-08-07, perplexity «Prism PHP prism-php/prism latest version 2026, Laravel 13 support,
compare laravel/ai»`:
- `prism-php/prism` — последний тег **v0.100.1 (2026-03-20)**, требует `php ^8.2`,
  `laravel/framework ^11|^12|^13`; **сообщество отмечает пакет как фактически неподдерживаемый**
  (основной контрибьютор отсутствует с марта 2026) — источники: packagist.org/packages/prism-php/prism,
  reddit r/laravel «Prism PHP unmaintained future AI libraries» (июнь 2026).
- **`laravel/ai` (Laravel AI SDK)** — first-party пакет Laravel 13, выпущен в связке с релизом
  фреймворка (2026-03-17), требует PHP 8.3+; покрывает генерацию текста, tool-calling агентов,
  эмбеддинги, аудио/изображения, векторные хранилища (pgvector) — источник: laravel.com/docs/13.x/ai-sdk.
  Документация рекомендует убирать прямые провайдерские SDK в его пользу.
- `RAG:✅ 2026-08-07, context7 `/laravel/ai`` — подтверждена поверхность метеринга: `Usage`
  (конструктор `promptTokens`, `completionTokens`, `cacheWriteInputTokens`, `cacheReadInputTokens`,
  `reasoningTokens`), `TextResponse(string $text, Usage $usage, Meta $meta)`, `StreamedAgentResponse`
  с `->usage`. Докстраница ветки `0.x` — пакет молодой.

**Вывод разведки (факт, не решение):** утверждение радара «`laravel/ai` зависит от Prism» и
«Prism — обязательный нижний слой» не подтверждается текущими источниками; выбор клиента —
экосистемное решение владельца, не волновой фазы Edufy.

---

## K. Расхождения канона, выявленные разведкой (без правки канона, D5)

| # | Расхождение | Почему это дефект | Кандидат-адресат |
|:-:|:--|:--|:--|
| H-1 | «Включение агента школе — через `features`/`feature_subscribables` (§3.10)» — этих таблиц в целевой схеме НЕТ (сняты D19 вместе с `revoltify/subscriptionify`) | механизм включения агента и инв. 45 (entitlement при публикации) ссылаются на несуществующий носитель — класс ложной посылки F-66/D34/D41/D50 | **P0.15** (адресат), реализация — порт в P8 + P9 |
| H-2 | Партиционирование `ai_tasks` по `created_at` (директива F-9) **структурно несовместимо** с частичным unique `(agent_code, subject_type, subject_id)` (DP-06 D-3/инв. 40): уникальный индекс партиционированной таблицы обязан включать ключ партиционирования | обе директивы канона нормативны, их пересечение невыполнимо — исполнитель выберет сторону наугад | **P0.4** (форма) — фаза несёт собственную редакцию с записью расхождения |
| H-3 | `ai_agents.autonomy` — DP-06 §4.2 и `07_AI_AGENTS_REGISTRY` §4 выносят **отрицательный вердикт** по school-level настройке; F-56 требует ровно обратного («autonomy — ключ `set_` с платформенным минимумом») | прямое противоречие директивы аудита и вердикта канона | **P0.9** |
| H-4 | Владелец `idt_knowledge_map` — `Tutoring` (карта §1), но волны `tut_`/`lsn_` в плане нет ни у одной фазы, а D30 адресовал person-level AI-носители фазе **P8** | носитель person-level ПДн ребёнка без волны-владельца = «есть у всех и ни у кого» (класс М-12) | **P0.9** (карта) / **P0.15** (волна) |
| H-5 | Ключей retention для `ai_tasks`/payload'ов в §3.12 нет ни одного, при том что F-9 требует retention, а D53 требует обработчик на каждый person-level контур | без ключа джоб retention неисполним, реестр D53 краснеет | **P0.15** (регистрация ключей) |
| H-6 | `ai_crisis_events` — три additive-дельты (`source_type`/`source_id`, `ai_task_id`, `source_ref`) к таблице, которой при greenfield не существует | «additive к несуществующей таблице» — тот же класс, что H-1 | фаза создаёт целевой редакцией, запись в Completion Notes |
| H-7 | §3.10 объявляет `ai_tasks.input jsonb` NOT NULL-полем строки, F-9 требует вынести payload в отдельную таблицу | форма носителя расходится между §3.10 и директивой аудита | **P0.4** |
| H-8 | Инв. 25 требует `ai_tasks`-строку на КАЖДОЕ сообщение мессенджера, инв. 40 требует partial-unique на `(agent_code, subject)` — prescreen-прогоны синхронно терминальны и в слот не попадают, но канон этого не оговаривает | буквальное чтение даёт unique-конфликт на повторной модерации того же сообщения | **P0.4/P0.11** |
| H-9 | Радар экосистемы называет Prism «обязательным нижним слоем» и точкой метеринга ControLLM; факт (§J.4) — Prism фактически не поддерживается, `laravel/ai` first-party | стековое решение экосистемы стоит на устаревшем факте | владелец (**OQ-18**) + обратный поток **P0.14** |
| H-10 | `08_AI_AGENT_LAYER` §0 фиксирует «AgenTools P0 не начат» — на 2026-08-07 существует ревизия спеки `2026-08` и PHP SDK `agentools/sdk` | вход дизайна устарел; фоллбэк D22 писался при другом факте | **P0.15** (актуализация §0/§5) |
| H-11 | `credit_price` у `ai_agents` есть, а тарифной сетки нет ни в одном документе (D9 EDUFY-2 — решение владельца) | цена прогона не определена ни для одного агента | владелец / **P9** |

---

## L. Отрицательные результаты (что искали и НЕ нашли)

- Ключа retention `ai_tasks`/prescreen в §3.12 — **0 совпадений**.
- Носителя «оценка стоимости до подтверждения» (ESTIMATE) — в схеме **нет**; DP-06 §5.2 держит
  как открытый вопрос.
- Спеки FSM-номера для `ai_tasks` в каталоге `processes/` — **нет**: машина живёт только в
  DP-06 §2.1 (в отличие от FSM-01..FSM-21, у которых есть отдельные спеки).
- Инвариантов, требующих логировать ЧТЕНИЕ `ai_crisis_events`/person-level профиля, — **нет**
  (это F-87, адресат P0.12; механизм — `AuditPort` P1.4).
- Правила поведения `ai_tasks` при отзыве консента `ai_behavior_analysis` — в каскадной матрице
  DP-08 §2.3 строки нет вовсе (это F-92).
- Второго носителя метеринга (usage-события) — в схеме **нет**: единственный носитель фактов
  прогона — поля `model`/`tokens_in`/`tokens_out`/`latency_ms` на `ai_tasks`.
