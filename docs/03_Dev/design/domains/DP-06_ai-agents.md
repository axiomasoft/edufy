---
tags: [edufy, design, domain-pass, ai-agents, loqum]
created: 2026-07-07
status: draft
moved-from: plans/EDUFY-2/root/10_design/domains/DP-06_ai-agents.md
---

# DP-06 — AI-агенты `ai_`/`tch_` + Loqum-стыковка

> Доменный проход P3.6 (D18). Авторинг: Fable 5, 2026-07-07. Источники:
> `02_DATA_MODEL.md` §3.10 (`ai_agents`/`ai_tasks`/`ai_lesson_summaries`/
> `ai_recommendations`/`tch_reports`), §5 (инв. 1, 5, 6, 8); `A-03_loqum-contract.md`
> §3–4 (контрактная поверхность, стадия готовности, дефицит «STT-only» профиля);
> `R-03_ai-agents-edu.md` (точность автопроверки, teacher-copilot паттерн editable-draft,
> расхождение по выжимке занятия); `10_design/domains/DP-03_journal.md` (контракт
> `jrn_submissions ↔ ai_tasks`, граница с этим проходом); `05-Projects/03-Packages/AgenTools/plans/AGENTOOLS/00_MASTER_PLAN.md`
> (D1–D14, статус спеки — design-фаза, P0 не начат). Факт as-is: миграции
> `ai_sessions`/`ai_vlm_results`/`ai_crisis_events` (репо `~/projects/edufy`). Методика —
> `phases/P3.md` Phase Context. Дельты фундамента НЕ вносятся в `02_DATA_MODEL.md`
> (консолидация в P4).

## 0. Факт as-is, важный для прохода

`ai_sessions`/`ai_vlm_results` (as-is, репетиторский AI-контур) — метрики сессии
и покадровый VLM-анализ тетради; НЕ используют `ai_tasks` (фундамент v2) — это
параллельный, более ранний AI-контур репетиторства (Module 4), не проходящий через
единый журнал агентов. `ai_crisis_events` (as-is) — `ai_session_id?` (nullable,
только урок), `student_id`, `trigger_source`, `category`, `confidence`,
`transcript_fragment`, `action_taken`, `parent_notified_at`, `reviewed_by/at/verdict`;
**нет** `ai_task_id` — кризис-детекция сегодня не проходит через реестр `ai_tasks`
вовсе. DP-04 D-1 (P3.4) уже расширил `ai_crisis_events +source_type/+source_id`
(полиморфный источник за пределы урока — переписка/соцсеть), но не тронул связь
с `ai_tasks`.

Реестр `ai_agents` (фундамент v2) — 8 кодов: `homework_check` (DP-03 — стык
формализован), `lesson_summary`, `report_dictation`, `recommendations`,
`moderation` (DP-04 — стык формализован), `crisis`, `tutor`, `school_copilot`.
Этот проход закрывает контракт для `lesson_summary`, `report_dictation`,
`recommendations`, `crisis`, `school_copilot` — `tutor` (Module 4, `ai_sessions`-
контур) и `moderation`/`homework_check` (уже закрыты DP-03/DP-04) вне периметра
детализации, кроме точек пересечения (единая FSM `ai_tasks`, единый ledger).

**Находка (не делта, факт архитектуры для явной фиксации):** платформа СЕГОДНЯ
имеет ДВА непересекающихся AI-контура: (1) `ai_sessions`/`ai_vlm_results`/
`ai_crisis_events` (репетиторский, реального времени, ДО фундамента v2, без
двухфазного подтверждения — VLM-хинты не требуют confirm по природе, это
tutor-режим `autonomy=assist`-эквивалент вне `ai_tasks`) и (2) `ai_tasks`
(фундамент v2, все НОВЫЕ агенты модулей 5–8). Слияние контуров — НЕ в скоупе
этого прохода (репетитор — as-is, работает); контракт стыка только там, где
кризис-детекция (общая для обоих контуров) требует единой точки ревью — см. §3 D-2.

## 1. Сценарный стресс-тест

| № | Сценарий | Прогон по модели | Находка |
|:-:|:--|:--|:--|
| 1 | Полный поток «Проверка ДЗ» (queued→…→completed→consume) | Контракт формы уже зафиксирован DP-03 §2.2 (граница прохода: там форма, здесь — сама FSM/lifecycle). `submitted` → `ai_tasks(agent_code=homework_check, confirm_required=true, status=queued)` → `running` (LLM-вызов) → `awaiting_confirmation` (output=preview, зеркалируется в `jrn_submissions.ai_*`) → учитель подтверждает → `confirmed` (атомарно с `jrn_marks` INSERT, DP-03 инв. 20) → `completed` (в той же транзакции — синхронный агент, credits списаны). | Без делты — форма уже в DP-03; здесь верифицирована FSM-механика (§2.1, §2.4). |
| 2 | Учитель правит AI-оценку перед подтверждением | `awaiting_confirmation → confirmed`: учитель меняет значение перед подтверждением (DP-03 §2.2.3, "accept ИЛИ override") — `ai_tasks.output` остаётся неизменным (запись предложения агента, историческая), финальное значение уходит в `jrn_marks.value`, НЕ в `ai_tasks.output` задним числом. | Без делты — `ai_tasks.output` уже immutable-запись предложения; редактирование живёт в домен-таблице (инв. 41 фиксирует это явно). |
| 3 | Учитель отклонил целиком | `awaiting_confirmation → rejected`, `rejected_reason` заполнен. Credits НЕ списаны (инв. 41). Учитель ставит оценку с нуля (`source=manual`, DP-03 §2.2.4) — НЕ новый `ai_tasks`, домен идёт мимо AI. | Без делты — `rejected` терминален без последующего action в рамках того же task'а. |
| 4 | Task завис (`running` > timeout) | Фундамент не содержит SLA/timeout-политики для `running`. Без сторожевого механизма task может висеть бесконечно (упавший воркер, потерянный LLM-callback), блокируя единственный активный слот на subject (см. сценарий 5). | ДЕЛЬТА (настройка, см. §4): `ai.task_running_timeout_minutes` — фоновый sweep переводит `running` в `failed(error=timeout)` по истечении. |
| 5 | Повторный запуск на той же сдаче (идемпотентность!) | Фундамент допускает создание второго `ai_tasks` на тот же `(subject_type, subject_id)`, пока первый ещё не завершён (двойной клик, race при `auto_on_submit`+ручном запросе) — привело бы к двум конкурирующим `awaiting_confirmation`, двум списаниям при неаккуратной реализации сервиса. | ДЕЛЬТА (схема, см. §3 D-3): частичный уникальный индекс — не более одного НЕтерминального `ai_tasks` на `(agent_code, subject_type, subject_id)`. Повторный запрос при уже активном task'е возвращает существующий (идемпотентно), не создаёт дубль. |
| 6 | LLM-провайдер упал (retry — тем же `credits_cost`?) | `running → failed`, `credits_cost` не начислен (compute произошёл, но не был доведён до `completed` — школа не платит за сбой провайдера, это операционные издержки платформы, не школы). Повторная попытка — НОВЫЙ `ai_tasks` (не resurrect старого), со своим `credits_cost`, снятым по актуальной `ai_agents.credit_price` на момент retry (может отличаться от первой попытки, если цена менялась) — старая запись остаётся аудируемым фактом сбоя. | Без схемной делты — закрывается правилом (инв. 41): retry = новая строка, не переиспользование старой; `credits_cost` НЕ переносится. |
| 7 | Отмена учеником сдачи во время проверки | `jrn_submissions` (DP-03) не имеет состояния «отозвано ученику» в своей FSM — гипотетический сценарий (ученик отменяет сдачу, пока AI её проверяет) сегодня НЕ поддержан доменом-источником. Если/когда появится — правило уже здесь: withdrawal подписки должен триггерить `ai_tasks → cancelled` (без списания), а не оставлять задачу проверять несуществующую сдачу. | ДЕЛЬТА процесса (инв. 44), НЕ схемы: правило cancellation-каскада зафиксировано здесь заранее, актуализируется, если DP-03 когда-либо добавит withdrawal-состояние (флаг для P4/P3.9, не блокирует). |
| 8 | Выжимка занятия: auto → настройка публикации `ai.summary_publication` | R-03 §Направление 3/Автономия: расходится с фундаментом — рыночный доминирующий паттерн «draft, then edit» (тьютор/учитель видит и может поправить перед отправкой), фундамент по умолчанию `immediate`. Enum уже содержит `after_teacher_review`, но это НЕ дефолт. | ДЕЛЬТА (настройка, см. §3 D-4/§4): новое enum-значение `draft_review_window` (авто-публикация по истечении окна, если учитель НЕ вмешался — мягкий гейт, не жёсткий confirm) + платформенный дефолт `ai.summary_publication` меняется `immediate → draft_review_window` (обосновано R-03, не архитектурный слом — `ai_lesson_summaries.visibility_status` уже поддерживает `draft`); companion-ключ `ai.summary_review_window_hours`. Агент `lesson_summary` остаётся `autonomy=auto` в реестре (task завершается без `ai_tasks`-confirm) — гейт реализован НЕ через `ai_tasks`, а через `visibility_status` домен-таблицы (мягче, дешевле, соответствует R-03 «edit-before-send», не «block-until-approve»). |
| 9 | Диктовка отчёта: Loqum-сессия → транскрипт → intent-роутинг → confirm → раскладка | `report_dictation` (autonomy=confirm) создаётся при завершении Loqum-сессии диктовки: `ai_tasks(agent_code=report_dictation, subject=NULL — цель ещё не определена, confirm_required=true)`. Агент структурирует транскрипт + определяет intent (`route_to ∈ {tch_reports, jrn_behavior_notes, soc_posts}`) → `output.route_to` + `output.draft`. Учитель подтверждает (видит распознанный intent, может поправить и intent, и текст) → `confirmed` создаёт строку в целевой таблице с `ai_task_id` (все три таблицы уже несут это поле — DP-03/DP-05 подтвердили `jrn_behavior_notes.ai_task_id`/`soc_posts.ai_task_id`-эквивалент, `tch_reports.ai_task_id` в фундаменте §3.10) → `completed`. **Loqum-допущение** `[зависит от Loqum P0.6/P2]`: A-03 §4.1 — Session API/profile model сегодня рассчитаны на двусторонний диалог, явного профиля «STT-only без ответа агента» нет; диктовка технически возможна (`turn_policy` допускает), но не обкатана Loqum-стороной. Не блокирует схему EDUFY (транскрипт приходит текстом независимо от профиля), но таймлайн реализации модуля 5 зависит от готовности Loqum P2/P3 (не эта программа). | ДЕЛЬТА (схема, см. §3 D-1): `ai_tasks +external_session_id str(100)?` — корреляция с Loqum `session_id` для аудита/дедупликации голосовых task'ов (нет FK — Loqum внешний сервис, id хранится как строка). |
| 10 | Рекомендация родителю (premium-gate) | `ai_recommendations(is_premium=true, status=draft)` создаётся `completed` task'ом (`autonomy=auto`, без confirm — контент генерируется полностью автономно, рынок подтверждает, R-03 Направление 3). Публикация родителю (`draft → published`) требует активной подписки/фичи (`feature_subscribables`, as-is) — школа/родитель может сгенерировать контент раньше, чем оплатить, но НЕ увидеть его без entitlement. | Без схемной делты — требует ИНВАРИАНТА (см. §4, инв. 45): entitlement-проверка ПРИ переходе `draft→published`, не при генерации (школа могла оплатить ПОСЛЕ генерации — контент не должен зависать недоступным дольше, чем нужно; и наоборот, если подписка кончилась МЕЖДУ генерацией и просмотром — не публиковать устаревшим правом). |
| 11 | Кризис-детекция end-to-end (SLA, эскалация, недоотключаемость) | Repetitorский контур (`ai_sessions`) детектирует кризис синхронно внутри VLM/диалогового пайплайна — НЕ через `ai_tasks` lifecycle (два-фазное подтверждение убило бы SLA, R-03 Направление 4 подтверждает: немедленное прерывание, без возврата). `ai_crisis_events` пишется напрямую; DP-04 D-1 уже расширил это на `msg_`/`soc_`-источники (полиморфный `source_type/source_id`). Отсутствует: аудируемая связь «какой ПРОГОН какого агента (модель/версия промпта) детектировал этот кризис» — важно для eval (P5) и юридической защитимости (кто/что решило). | ДЕЛЬТА (схема, см. §3 D-2): `ai_crisis_events +ai_task_id? → ai_tasks` (nullable, чисто аудиторская связь — НЕ гейт; запись в `ai_crisis_events` и уведомление происходят НЕЗАВИСИМО от состояния этого task'а, если он вообще существует). Инвариант (§4, инв. 39) закрепляет: кризис-путь НИКОГДА не проходит через `awaiting_confirmation`. |
| 12 | Школьный копайлот (assist-запрос) | `school_copilot` (`autonomy=assist`) — Q&A по школьным данным, ephemeral (не создаёт домен-строку). `ai_tasks(confirm_required=false)`, FSM: `queued → running → completed` напрямую (пропускает `awaiting_confirmation`/`confirmed` — assist-режим не требует человеческого подтверждения, т.к. нет write-эффекта, только чтение+ответ). Что агент ВИДИТ — вопрос гранта, не схемы (уже решено P2.2 ACCESS_MODEL: «AI-агент как субъект доступа», capability vs runtime-scope). | Без схемной делты — FSM уже допускает прямой путь `running→completed` для `confirm_required=false` (инв. подтверждён §2.1); ссылка на P2.2 для видимости данных, не повтор здесь. |

**Итог стресс-теста:** 12 сценариев прогнаны (≥12 ✅, идемпотентность/зависание/
retry/отклонение — присутствуют ✅). 4 схемные дельты (external_session_id — D-1,
ai_task_id на crisis_events — D-2, partial unique index — D-3, seed-расширение
`ai.summary_publication` — D-4), 7 новых инвариантов (39–45), 3 новых/изменённых
`set_`-ключа (2 новых + 1 изменённый дефолт+enum), 1 Loqum-допущение помечено
`[зависит от Loqum P0.6/P2]` (сценарий 9), таблица статус×credits×side-effects
(§2.4) обязательная, вердикт о достаточности 8 статусов `ai_tasks` (§2.1).

## 2. Процессы

### 2.1 FSM: `ai_tasks.status` — верификация полноты (вердикт: 8 статусов достаточны)

```mermaid
stateDiagram-v2
  [*] --> queued: сервис создаёт task\n(agent_code, subject?, confirm_required)
  queued --> running: воркер забирает\n(LLM/агент-вызов начат)
  queued --> cancelled: subject отозван до старта\n(инв. 44)
  running --> awaiting_confirmation: confirm_required=true\n(output=preview записан)
  running --> completed: confirm_required=false\n(auto/assist — домен-действие\n+ списание в ОДНОЙ транзакции)
  running --> failed: провайдер упал / исключение\n(credits НЕ списаны, инв. 41)
  running --> cancelled: subject отозван во время running\n(инв. 44)
  running --> failed: timeout sweep\n(ai.task_running_timeout_minutes, инв. 43)
  awaiting_confirmation --> confirmed: человек подтверждает\n(accept as-is ИЛИ override значения)
  awaiting_confirmation --> rejected: человек отклоняет целиком\n(rejected_reason)
  awaiting_confirmation --> cancelled: subject отозван, пока ждёт confirm\n(инв. 44)
  confirmed --> completed: домен-действие исполняется\n(синхронно, та же/следующая транзакция)\n+ списание credits (инв. 6/41)
  completed --> [*]
  rejected --> [*]
  failed --> [*]
  cancelled --> [*]
```

**Вердикт о достаточности (обязательный выход item'а):** 8 статусов фундамента
(`queued/running/awaiting_confirmation/confirmed/rejected/completed/failed/
cancelled`) **ДОСТАТОЧНЫ** для всех 12 сценариев прохода. Два кандидата на
расширение рассмотрены и ОТКЛОНЕНЫ явно:

- **`awaiting_input`** (запрошено «нужен ли?» в ТЗ item'а) — НЕ нужен. `ai_tasks`
  моделирует «один прогон агента → один результат → одно подтверждение», не
  многоходовый диалог с доуточнениями (это зона будущего Scenario Runner
  AgenTools, D11 плана AGENTOOLS — «сценарии как данные», ЕЩЁ не спроектирован,
  P0 не начат). Если агенту не хватает данных для ответа — это `failed` с
  `error='insufficient_context'` (диагностируемый сбой, не новое состояние) или
  агент попросту не создаёт task, а UI показывает форму до вызова. Ephemeral-
  уточнения `school_copilot` (сценарий 12) живут в UI-слое (чат-история вне
  `ai_tasks`), не в этой FSM.
- **`expired`** (запрошено «нужен ли?») — НЕ нужен как отдельный enum. Два
  разных случая, которые можно было бы назвать «expired», уже разведены иначе:
  зависший `running` → `failed(error=timeout)` (сторожевой sweep, инв. 43);
  давно висящий `awaiting_confirmation` (учитель месяц не проверял ДЗ) —
  сознательно НЕ auto-expire (инв. 43) — задача журнала может ждать человека
  сколько угодно, это корректное бизнес-состояние (ДЗ не проверено — статус
  `jrn_submissions` тоже не продвинется, видимо в UI как «на проверке»),
  напоминание — через `ntf_` (P3.8), не мутация состояния.

### 2.2 Sequence: двухфазное подтверждение (обобщение DP-03 §2.2 на все `autonomy=confirm` агенты)

```mermaid
sequenceDiagram
  participant S as Сервис-инициатор (jrn_submissions / tch_reports / Loqum-webhook)
  participant T as ai_tasks
  participant A as LLM/агент-провайдер
  participant H as Человек (учитель/родитель, по контексту)
  participant D as Домен-таблица (jrn_marks / tch_reports / jrn_behavior_notes / soc_posts)
  participant L as bil_credit_entries

  S->>T: create(agent_code, subject?, confirm_required=true, status=queued)
  T->>A: dispatch(input)
  A-->>T: output (preview) → status=awaiting_confirmation
  T-->>S: зеркалирование preview в domain-поля (напр. jrn_submissions.ai_feedback)
  H->>T: confirm(accept | override(value)) | reject(reason)
  alt подтверждено
    T->>T: status=confirmed
    T->>D: INSERT домен-строка (ai_task_id=T.id, значение — от H, не от A.output)
    T->>T: status=completed
    T->>L: consume-запись (delta=-credits_cost), credit_entry_id backfill
  else отклонено
    T->>T: status=rejected (rejected_reason)
    Note over D: домен-строка НЕ создаётся этим task'ом;<br/>человек действует вручную (source=manual)
  end
```

### 2.3 Sequence: диктовка (Loqum → структурирование → intent-роутинг → confirm → раскладка)

```mermaid
sequenceDiagram
  participant Lq as Loqum-сессия (STT)
  participant T as ai_tasks (report_dictation)
  participant A as Агент-структуризатор
  participant H as Учитель
  participant D as tch_reports / jrn_behavior_notes / soc_posts

  Lq-->>T: session завершена → create(agent_code=report_dictation,<br/>external_session_id=Lq.session_id,<br/>subject=NULL, confirm_required=true, status=queued)
  T->>A: dispatch(raw_transcript)
  A-->>T: output={route_to, structured_draft} → status=awaiting_confirmation
  T-->>H: показать распознанный intent + черновик (оба редактируемы)
  H->>T: confirm(route_to подтверждён|изменён, draft подтверждён|изменён)
  T->>T: status=confirmed
  T->>D: INSERT в ЦЕЛЕВУЮ таблицу по (возможно скорректированному) route_to,<br/>ai_task_id=T.id
  T->>T: status=completed → списание
```

**Примечание [зависит от Loqum P0.6/P2]:** до готовности профиля «STT-only» на
стороне Loqum (A-03 §4.1) этот поток технически реализуем через существующий
двусторонний Session API (агент просто не генерирует голосовой ответ, `turn_policy`
допускает подавление TTS-фазы), но не обкатан и не имеет явного примера в
спеках Loqum — операционный риск (не архитектурный) для реализации модуля 5.

### 2.4 Таблица статус × credits × side-effects (обязательный выход item'а)

| Статус | Credits (`bil_credit_entries`) | Side-effects | Терминален? |
|:--|:--|:--|:-:|
| `queued` | нет | нет (только строка `ai_tasks` создана) | нет |
| `running` | нет | нет (LLM-вызов в процессе, ничего не персистится в домен) | нет |
| `awaiting_confirmation` | нет | `ai_tasks.output` записан + зеркалирование preview в domain-поля (напр. `jrn_submissions.ai_*`) — НЕ финальное домен-действие | нет |
| `confirmed` | нет (списание — следующим шагом, см. инв. 41/42) | домен-действие исполняется атомарно с этим переходом (INSERT в целевую таблицу, `ai_task_id` проставлен) | нет (для MVP-агентов — мгновенный переход в `completed`) |
| `completed` | ровно одна `consume`-запись (`delta=-credits_cost`), `credit_entry_id` backfilled | домен-действие durable (уже исполнено на шаге `confirmed`, либо — для `confirm_required=false` агентов — исполняется В ЭТОМ ЖЕ переходе) | ДА |
| `rejected` | нет | нет (человек действует мимо AI, `source=manual` на домен-уровне) | ДА |
| `failed` | нет | нет; `error` заполнен; допускает retry НОВЫМ task'ом (не resurrect) | ДА |
| `cancelled` | нет | нет; триггер — отзыв subject'а домен-стороной (инв. 44) или явная отмена зависшего task'а | ДА |

## 3. Дельта к 02_DATA_MODEL

| # | Таблица | Изменение | Зачем | Тип |
|:-:|:--|:--|:--|:--|
| D-1 | `ai_tasks` | `+external_session_id str(100)?` | Сценарий 9: корреляция голосового `ai_tasks` с Loqum `session_id` для аудита/дедупликации — Loqum внешний сервис (не FK, просто строковый референс, паттерн уже принят для внешних платёжных провайдеров `bil_payments.external_id`). | additive nullable |
| D-2 | `ai_crisis_events` | `+ai_task_id? → ai_tasks` | Сценарий 11: чисто аудиторская связь «какой прогон агента детектировал» — НЕ гейт, запись/уведомление кризиса не зависят от состояния этого task'а (инв. 39). Кросс-домен: таблица определена фундаментом §3.10 M1, изменяется этим проходом — флагировано для консолидации P4 (как DP-04 D-1 на ту же таблицу — итого у `ai_crisis_events` теперь 3 дельты: source_type/source_id (DP-04) + ai_task_id (здесь), консолидировать одним ALTER в P4). | additive nullable |
| D-3 | `ai_tasks` | Частичный уникальный индекс: `unique(agent_code, subject_type, subject_id) WHERE status IN ('queued','running','awaiting_confirmation')` | Сценарий 5: не более одного НЕтерминального task'а на один subject — идемпотентность повторного запроса, БД-уровень (не только сервисная проверка). | индекс (additive, без нового поля) |
| D-4 | `set_definitions` (seed-метаданные, не схема) | `ai.summary_publication`: enum расширяется `immediate/on_request/after_teacher_review` → `+draft_review_window`; **платформенный дефолт меняется** `immediate → draft_review_window`; новый companion-ключ `ai.summary_review_window_hours` | Сценарий 8, R-03 расхождение с фундаментом: рыночный паттерн «draft, then edit» — мягкий гейт через `visibility_status` домен-таблицы (уже `draft/published/suppressed`), не через `ai_tasks`-confirm (агент остаётся `autonomy=auto`, дешевле, чем ретрофит confirm-режима). Кросс-домен: ключ определён фундаментом §3.12/P2, значение/дефолт уточняет этот проход — флагируется для консолидации P4 (паттерн DP-03 D-3). | seed-данные, cross-domain (owner: `set_`/P2) |

Схема `ai_agents`/`tch_reports`/`ai_recommendations` — делт не требуется:
сценарии 3, 6, 10, 12 закрываются правилами/инвариантами и уже существующими
полями (`rejected_reason`, `credits_cost` per-row, `is_premium`+as-is
`feature_subscribables`, `confirm_required=false`-путь FSM) — не новыми
колонками (YAGNI, тот же принцип, что DP-02/DP-03).

## 4. Инварианты и настройки

### 4.1 Новые инварианты (нумерация продолжает `02_DATA_MODEL.md §5` + DP-01 §4.1 (9–12) + DP-02 §4.1 (13–18) + DP-03 §4.1 (19–24) + DP-04 §4 (25–30) + DP-05 §4 (31–38), консолидация в P4)

39. Кризис-детекция (`ai_crisis_events` запись + уведомление, DP-04 SLA)
    НИКОГДА не проходит через `awaiting_confirmation`: агент `code=crisis`
    либо не создаёт `ai_tasks` вовсе (репетиторский контур — прямая запись),
    либо, если создаёт (для аудита текстовых источников msg_/soc_), обязан
    иметь `confirm_required=false` и завершаться `queued→running→completed`
    в одной непрерывной операции, атомарной с записью `ai_crisis_events` —
    усиление DP-04 инв. 29 применительно к самому агенту (fail-open,
    безусловно от человеческого ревью).
40. Не более одного НЕтерминального `ai_tasks`
    (`status ∈ {queued,running,awaiting_confirmation}`) на
    `(agent_code, subject_type, subject_id)` — enforced частичным уникальным
    индексом (D-3); повторный запрос на активный subject возвращает
    существующий task, не создаёт конкурирующий дубль.
41. Списание (`bil_credit_entries entry_type=consume`) применяется В ТОЙ ЖЕ
    транзакции, что и переход `ai_tasks → completed`, с backfill
    `credit_entry_id` (усиление инв. 6 применительно к границе транзакции);
    `failed`/`cancelled`/`rejected` НИКОГДА не порождают `consume`-запись,
    даже если LLM-провайдер уже понёс реальный compute-cost — этот cost
    операционный (платформы), не передаётся школе; retry — НОВАЯ строка
    `ai_tasks` с независимым `credits_cost`, не переиспользование/резюме
    старой (нет двойного списания за одну неудачную попытку).
42. Для `autonomy=confirm` агентов домен-действие (INSERT/UPDATE в целевой
    таблице) исполняется атомарно С переходом `awaiting_confirmation →
    confirmed` (контракт по-агентно, напр. DP-03 §2.2); переход `confirmed →
    completed` (+списание) следует в той же служебной операции для всех
    зарегистрированных MVP-агентов (нет асинхронного домен-действия сегодня —
    зазор между `confirmed` и `completed` документирован для forward-compat,
    не используется реальным кодом до появления агента с асинхронным
    исполнением действия).
43. `running`-задачи старше `ai.task_running_timeout_minutes` переводятся
    фоновым sweep'ом в `failed(error='timeout')` — не остаются висеть
    бессрочно; `awaiting_confirmation`-задачи НЕ имеют TTL и НЕ авто-
    истекают тем же (или любым) механизмом — ожидание человеческого решения
    (напр. непроверенное ДЗ) — легитимное долгоживущее состояние, эскалация
    — через напоминание `ntf_` (P3.8), не мутация статуса.
44. Отзыв/удаление subject'а (`uuidMorphs`, напр. withdrawal `jrn_submissions`
    — если/когда появится такое состояние в домене-источнике) при
    НЕтерминальном `ai_tasks` триггерит переход в `cancelled` (без списания);
    ответственность за инициацию каскада — у домен-сервиса, владеющего
    subject'ом (нет физического FK у `uuidMorphs`, значит нет БД-каскада —
    правило enforced в коде, не в схеме).
45. Публикация premium-контента (`ai_recommendations`/`ai_lesson_summaries`
    `draft → published`) перепроверяет entitlement держателя (`feature`-грант,
    as-is `feature_subscribables`) В МОМЕНТ публикации, не в момент генерации
    — контент, сгенерированный до оплаты, публикуется сразу при появлении
    granta; контент, чей grant истёк между генерацией и просмотром, не
    публикуется устаревшим правом.

### 4.2 Новые/изменённые настройки `set_` (пополнение `02_DATA_MODEL.md §3.12`, счётчик: **2 новых ключа + 1 изменённый (дефолт+enum)**, категория `ai`)

| key | тип | дефолт | уровни | закрывает |
|:--|:--|:--|:--|:--|
| `ai.task_running_timeout_minutes` | int (1–120) | 10 | school | сценарий 4/инв. 43 — порог зависания `running`-задачи до авто-fail |
| `ai.summary_review_window_hours` | int (0–24) | 2 | school | сценарий 8 — окно мягкого ревью учителем перед авто-публикацией выжимки (companion к `ai.summary_publication=draft_review_window`) |
| `ai.summary_publication` (as-is ключ, §3.12) | enum(`immediate`/`on_request`/`after_teacher_review`/**`draft_review_window`** — новое значение) | **изменён**: `immediate` → `draft_review_window` | school, user(родитель: только сузить) | сценарий 8/R-03 — рыночный дефолт «draft, then edit» вместо мгновенной публикации; школа может вернуть `immediate`, если хочет (не hard floor — UX-развилка, не safety-граница, поэтому не platform_minimum-constraint) |

**Явно НЕ добавлено (открытый вопрос §5.1):** `ai_agents.autonomy` (auto/confirm/
assist) остаётся полем ПЛАТФОРМЕННОГО реестра, не school-level `set_`-ключом —
для `homework_check`/`moderation`/`crisis` это уже HARD floor (D13-аналог,
DP-03/DP-04), для `lesson_summary`/`recommendations`/`report_dictation`/
`school_copilot` пилотные школы пока не запрашивали per-school релаксацию —
решено не превентивно превращать это в настройку (D16 закрывает РЕАЛЬНЫЕ
развилки, не гипотетические).

## 5. Открытые вопросы

1. **Должна ли `ai_agents.autonomy` стать school-level `set_`-ключом** (см.
   §4.2 примечание) — не блокирует MVP, пересмотреть, если пилотная школа
   явно попросит более/менее строгий режим для конкретного агента.
2. **Оценка стоимости ДО подтверждения** — учитель на экране `awaiting_
   confirmation` видит преимущественно предложение агента, но не оценённую
   стоимость (`credits_cost` вычисляется по факту `tokens_in/out`, известных
   только после завершения LLM-вызова) — показывать ли ESTIMATE до подтверждения
   (полезно для «кризис-режима бюджета», сценарий bil_ P3.7) — продуктовый
   вопрос, адресат P3.7/UI-реализация.
3. **Retry-политика** (сколько раз/кем инициируется повторный запуск после
   `failed`) — сегодня зафиксировано только правило независимого списания
   (инв. 41), но не UX/автоматика retry (ручная кнопка «повторить» vs авто-
   retry N раз) — адресат реализации, не блокирует схему.

## Completion

Сценариев: 12 (≥12 ✅, идемпотентность/зависание/retry/отклонение —
присутствуют ✅). FSM `ai_tasks` полная с явным вердиктом о достаточности 8
статусов (`awaiting_input`/`expired` рассмотрены и отклонены с обоснованием) ✅.
Таблица статус×credits×side-effects присутствует (§2.4) ✅. Дельта-секция: 3
схемные (external_session_id — D-1, ai_task_id на crisis_events — D-2, partial
unique index — D-3) + 1 seed-дельта (D-4, `ai.summary_publication`) ✅.
Loqum-допущение помечено `[зависит от Loqum P0.6/P2]` (сценарий 9, §2.3) ✅.
Противоречий фундаменту не найдено — все находки укладываются как углубление/
уточнение (Phase Context методика); одно расхождение с research (R-03,
выжимка занятия) закрыто настройкой (D-4), не молчаливым решением.
