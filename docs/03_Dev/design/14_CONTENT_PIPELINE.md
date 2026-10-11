---
tags: [edufy, design, content-pipeline, video, production]
created: 2026-07-08
status: draft
moved-from: plans/EDUFY-2/root/10_design/14_CONTENT_PIPELINE.md
---

# 14 — Контент-продакшн пайплайн (`vid_`/`cnt_`): драматургия→сценарий→сториборд→генерация→QA

> Item плана: P7.5 (D27). Авторинг: Fable 5, 2026-07-08. Разворачивает Блоки 2–4
> `artifacts/edufy-additional.md` (драматургический анализ → декомпозиция дисциплин
> и сценарии → автоматизированная генерация раскадровки и видео) в доменную модель
> batch-производства видео-курсов. Схема после P4 заморожена (D22/D24) — все таблицы
> этого дока additive-only, помечены `(P7 D-x)`, в `02_DATA_MODEL.md` их сведёт
> ТОЛЬКО P7.8 (§9 этого дока — локальный schema-delta для сбора).

## 0. Источники и scope

**Источники:** `artifacts/edufy-additional.md` Блоки 2–4 (драматургия/шаблоны →
декомпозиция дисциплины/сценарий → AI-сториборд/генерация/консистентность);
`R-07_video-pipeline-costs.md` §A (себестоимость/провайдеры/консистентность,
амортизационная находка «производить в первую очередь дефолт-уровень `kb_`»);
`13_KNOWLEDGE_BASE.md` (педмодель уровня 1 — пайплайн ПОТРЕБЛЯЕТ `kb_entries`
как источник контента, не производит знание заново); `domains/DP-07_billing-
credits.md` (единая точка списания — `ai_tasks`/ledger, паттерн CreditLedgerService);
`08_AI_AGENT_LAYER.md` (агент-джоба паттерн, `prepare(args)`); `11_EVAL_SAFETY.md`
(модерация-гейт-паттерн — «контент, читаемый детьми, не публикуется без ревью»,
переиспользуется здесь как принцип, не код); `02_DATA_MODEL.md` §0 (конвенции DDL)
+ §1 (`lsn_media` — паттерн ссылки на object storage) + §3.10/§3.11 (`ai_tasks`/
`ai_agents`/`bil_` as-is механика биллинга-по-задаче).

**Scope Included:** (a) домен `vid_`/`cnt_` (video course, module/lesson, scene/
shot, script, storyboard, generation job, template, style profile, версия/статус);
(b) библиотека драматургических шаблонов + ротация/перемешивание; (c) конвейер
как FSM: decompose→script→storyboard→generate(audio+video)→consistency-check→
assemble→QA-review→publish; (d) provider-абстракция (video-gen/TTS сменяемы);
(e) human-QA/модерация-гейт перед публикацией ученикам; (f) крючки себестоимости/
кредитов (генерация-джоба = `ai_tasks`-запись); (g) консистентность (`style_
profile`: персонаж/палитра/тон/голос).

**Scope Excluded:** real-time генерация в диалоге (P7.6 — контур ОТВЕЧАЕТ, этот
пайплайн производит библиотеку fallback-сегментов, которую P7.6 читает); ценовые
числа (P7.7 — здесь только крючки/точки списания, не тарифы); правка
`02_DATA_MODEL.md` (P7.8 — здесь только локальный schema-delta §9); база знаний
как источник (P7.4 — пайплайн ПОТРЕБЛЯЕТ `kb_entries`, не проектирует резолюцию
заново); реальный выбор вендора видео-ген/TTS (config уровня реализации).

## 1. Домен `cnt_`/`vid_` — сущности

Нотация как в `02_DATA_MODEL.md` §0: `колонка тип` · `?` = nullable · `→ таблица`
= FK · `=x` = default · `ts` = timestamps. `id uuid PK` у всех таблиц.
Разведение префиксов: **`cnt_`** — контентная структура курса (что и в каком
порядке учим, драматургия, сценарий — доменный уровень, близко к `kb_`/`edu_`);
**`vid_`** — производственно-технический контур (сториборд/сцены/джобы/ассеты —
как именно это рендерится). Разделение осознанное: контент-редактор работает с
`cnt_`, production-воркер — с `vid_`, границы совпадают со Scope Included (a).

### 1.1 `cnt_style_profiles` — профиль консистентности `(P7 D-6)`

Персонаж/палитра/тон/голос — переиспользуется КУРСОМ/дисциплиной (Блок 4.3),
не копипастится в промпты каждой генерации (Code Guidance P7.5: «консистентность
= FK на style_profile»).

`title str(255) · description text? · character_sheet_ref uuid? → att_files
(референс-листы персонажа — техника-дефолт R-07 §A.3, character sheets, не
LoRA) · palette jsonb? (цветовая схема/стилистика графики) · voice_profile_ref
str(255)? (провайдер-нейтральная ссылка на голосовой профиль/voice-id TTS —
само значение живёт вне схемы, у провайдера) · tone str(100)? (эмоциональный
тон/тембр, Блок 4.3) · locked_at ts? (момент фиксации character-lock —
R-07 §A.3: разовая стоимость ≈745–3807 ₽/персонаж, амортизируется через эту
сущность) · created_by → users · ts`

### 1.2 `cnt_templates` — библиотека драматургических шаблонов `(P7 D-7)`

Блок 2: 10–30 шаблонов (хук→адаптация→драматургическое обрамление, Блок 2.3),
синтез классической драматургии + YouTube-научпоп приёмов (Блок 2.2).

`template_key str(60) unique · title str(255) · structure jsonb (типовая
структура сценария — беаты: hook/main-adaptation/dramatic-frame, Блок 2.3, поля
свободные per шаблон) · style_tags jsonb? (клиффхэнгер/динамичная смена планов/
интерактив — Блок 2.2, для отбора под возраст/дисциплину) · target_age_min
smallint? (0–18) · target_age_max smallint? (0–18) · is_active bool=true · ts`

Диапазон 10–30 шаблонов (Блок 2.5) — количество записей, не поле схемы; сама
таблица не ограничивает объём библиотеки.

### 1.3 `cnt_courses` — видео-курс по теме `(P7 D-8)`

Верхнеуровневая сущность продукта. **Ключевое архитектурное решение (прямая
проекция находки R-07 §A.4):** курс ссылается на КОНКРЕТНЫЙ `kb_entries` (не на
`kb_topics` напрямую) — это переносит уже готовую scope-резолюцию `kb_` (§2
`13_KNOWLEDGE_BASE.md`: platform/region/school/class + override/additive) на
курс БЕЗ повторного изобретения механизма наследования для видео. Курс,
произведённый для платформенного/регионального `kb_entry`, автоматически
наследует широкий охват (R-07: 5 000–50 000 просмотров/год → 2.3–109 ₽/просмотр);
курс для school-override `kb_entry` — узкий охват (570–10 944 ₽/просмотр) —
экономика видна из связи, без дублирования scope-полей на `cnt_courses`.

`kb_entry_id → kb_entries · discipline_id? → edu_disciplines (денорм для
запросов, дублирует `kb_topics.discipline_id` через `kb_entry_id→kb_topics`) ·
title str(255) · style_profile_id → cnt_style_profiles · status str(20)=draft
(draft/in_production/published/archived) · ts`

### 1.4 `cnt_modules` — модуль/подглава курса `(P7 D-9)`

Блок 3.1: курс разбивается на логические подглавы; Блок 3.2: хронометраж
строго 10–18 минут на готовый ролик. Модуль — субъект FSM конвейера (§3).

`course_id → cnt_courses · sequence smallint · title str(255) · summary text? ·
target_duration_minutes smallint (10–18, Блок 3.2, constraint на уровне
приложения) · status str(25)=decomposed (decomposed/scripted/storyboarded/
generating/consistency_checked/assembled/qa_pending/published/rejected/
archived — FSM §3) · age_rating str(4) (0+/6+/12+/16+/18+) · age_rating_basis text · age_rated_by → users · age_rated_at ts · production_manifest jsonb · ts`
`unique(course_id, sequence)`
**P15.1/D144.** Возрастной блок и `production_manifest` — носители публикации, спроектированные заново: в прежней редакции DDL их не было, хотя roadmap считал регуляторные поля существующими. `production_manifest` — неизменяемый снимок на момент публикации (маркировка AI-контента, журнал генераций, доказательство творческого вклада). Возраст курса не хранится: это MAX по опубликованным модулям. Отдельной колонки `ai_generated` нет — это поле манифеста. Публикация требует заполненных `age_rating`, `age_rating_basis` и `production_manifest`.

### 1.5 `cnt_scripts` — литературный сценарий `(P7 D-10)`

Блок 3.3–3.4: сценарий жёстко разделён на визуальный и аудио потоки, финал —
документ, готовый к передаче художникам без уточнений.

`module_id → cnt_modules · template_id → cnt_templates (выбран ротацией, §2) ·
version int=1 · visual_stream text (что происходит на экране по времени —
действия/графика/анимация/локации, Блок 3.3) · audio_stream text (полный текст
закадрового голоса + интонации/паузы, Блок 3.3) · status str(15)=draft
(draft/approved) · approved_by? → users · ai_task_id? → ai_tasks (агент-
генератор сценария, §6) · ts`
`unique(module_id, version)`

### 1.6 `vid_storyboards` — раскадровка `(P7 D-11)`

Блок 4.1: AI-сториборд декомпозирует сценарий на кадры (композиция/ракурс/
визуальные элементы).

`module_id → cnt_modules · script_id → cnt_scripts · ai_task_id? → ai_tasks ·
status str(15)=draft (draft/approved) · approved_by? → users · ts`
`unique(module_id, script_id)`

### 1.7 `vid_scenes` — кадр/сцена раскадровки `(P7 D-12)`

`storyboard_id → vid_storyboards · sequence smallint · description text
(композиция/ракурс/ключевые визуальные элементы плана, Блок 4.1) ·
duration_seconds smallint? · reference_image_ref uuid? → att_files (референс
кадра для консистентности сцены) · ts`
`unique(storyboard_id, sequence)`

### 1.8 `vid_generation_jobs` — джоба генерации `(P7 D-13)`

Единица async-работы (video-gen/TTS/consistency-check/сборка), живёт в
очереди/воркере, не в PG-транзакции (Code Guidance). Каждая джоба = ровно один
`ai_tasks` (§6 — единая точка биллинга/аудита, паттерн CreditLedgerService
DP-07 §2.1, инв. 41 DP-06).

`module_id → cnt_modules · scene_id? → vid_scenes (NULL = джоба на весь модуль —
итоговая TTS-дорожка/сборка/consistency-check, не привязана к одной сцене) ·
job_type str(20) (video_gen/tts/consistency_check/assembly) · provider_adapter
str(40) (имя ВНУТРЕННЕГО адаптера — «kling»/«veo»/«elevenlabs»/«yandex_
speechkit» и т.п. как СТРОКОВОЕ значение поля, не имя вендора, зашитое в
схему/структуру таблицы — таблица нейтральна к вендору, §4) · status str(15)
=queued (queued/running/succeeded/failed/retrying) · attempt smallint=1 ·
ai_task_id → ai_tasks · output_asset_id? → vid_assets · error text? ·
started_at ts? · finished_at ts? · ts`
**P15.1/D145.** Повтор — новая строка `vid_generation_jobs` с тем же
`module_id`/`scene_id`/`job_type`, `attempt = prev + 1` и собственным
`ai_task_id`. `retrying` значит «упала и перевыставлена», не инкремент
`attempt` в той же строке: инкремент затёр бы `ai_task_id` первой попытки.
Потолок — `content.max_job_attempts`. Значения enum статуса не меняются.
`index(module_id, status) · index(job_type, status)`

### 1.9 `vid_assets` — сгенерированный медиа-ассет `(P7 D-14)`

Бинарь — object storage, в PG только ссылка (паттерн as-is `lsn_media`,
Code Guidance).

`module_id → cnt_modules · scene_id? → vid_scenes (NULL = ассет уровня модуля —
финальный рендер/сведённая аудиодорожка) · asset_type str(20) (video_clip/
audio_track/final_render) · storage_ref str(500) (ключ/URL объектного хранилища)
· duration_seconds smallint? · mime_type str(100)? · generation_job_id →
vid_generation_jobs · ts`
`index(module_id, asset_type)`

### 1.10 `cnt_qa_reviews` — модерация-гейт перед публикацией `(P7 D-15)`

Инвариант (§8.b): `cnt_modules.status` не может перейти в `published` без
проходной строки здесь — паттерн D13/`kb_entries` §6.c `13_KNOWLEDGE_BASE.md`
(контент, видимый детям, не публикуется без человеческого ревью).

`module_id → cnt_modules unique · reviewed_by → users · verdict str(15)
(approved/rejected/needs_rework) · consistency_ok bool (сверка со style_
profile — §7) · notes text? · reviewed_at ts · ts`

## 2. Библиотека шаблонов: ротация и перемешивание (Блок 2.5)

**Проблема брифинга:** «в рамках изучения одной дисциплины предусмотреть
механизм ротации и перемешивания» — анти-привыкание, охват разных типов
восприятия.

**Алгоритм (сервисный код, БЕЗ отдельной таблицы учёта использования —
Code Guidance: «хранение — таблица templates + выбор в рантайме»):** при
декомпозиции модуля (переход `decomposed→scripted`, §3) сервис выбора шаблона:

1. Собирает кандидатов `cnt_templates(is_active=true)`, отфильтрованных по
   `target_age_min/max` (пересечение с возрастом целевой аудитории курса —
   тот же принцип «диапазон, не ступень», что у `kb_entries.age_min/max`,
   §2.1 `13_KNOWLEDGE_BASE.md`).
2. Запрашивает последние N (anti-repeat window, `N` = настройка `content.
   template_rotation_window`, §9 — configurability-first, D16, дефолт-кандидат
   5) `template_id` из `cnt_scripts` через `cnt_modules.course_id →
   cnt_courses.discipline_id` той же дисциплины, отсортированных по
   `created_at desc`.
3. Исключает эти N из кандидатов (anti-repeat); если после исключения
   кандидатов не осталось (маленькая библиотека/узкая дисциплина) — окно
   схлопывается до `N-1` и т.д., минимум 1 (не блокировать декомпозицию
   пустым множеством).
4. Из оставшихся кандидатов — псевдослучайный выбор с **per-дисциплина seed**
   (детерминированный для воспроизводимости отладки: тот же курс+модуль при
   повторном прогоне декомпозиции без ручного вмешательства получает тот же
   шаблон, пока библиотека не изменилась — свойство, аналогичное «детерминизм»
   §4 `13_KNOWLEDGE_BASE.md` для kb-резолюции, здесь применённое к выбору, а не
   к контенту).

Учёт использования — читается из `cnt_scripts` (уже существующей таблицы),
отдельная таблица логов не нужна (YAGNI, паттерн DP-07 §3 про `bil_credit_
accounts`/`bil_invoices`: «схемных делт не требуется, достаточно вычисления»).

## 3. Конвейер как FSM

Блоки 3–4 целиком — от структурированного материала до готового ролика.
Состояния — `cnt_modules.status` (§1.4). Механика FSM (переходы/guard/rollback)
— кандидат `packages/StateMachine` (`statecraft`, реестр Packages, README
Brain §3) как реализационный механизм; **здесь только состояния/переходы
декларативно**, не реализация (Implementation Rules — «сослаться, не
реализовывать»).

```mermaid
stateDiagram-v2
    direction LR
    [*] --> decomposed: курс/модуль создан (декомпозиция дисциплины, Блок 3.1)
    decomposed --> scripted: cnt_scripts создан+approved (шаблон выбран §2)
    scripted --> storyboarded: vid_storyboards+vid_scenes сгенерированы+approved
    storyboarded --> generating: vid_generation_jobs (video_gen+tts) запущены
    generating --> consistency_checked: consistency_check job (§7) прошёл
    generating --> generating: retry джобы (attempt++, failed→queued)
    consistency_checked --> assembled: assembly job (сведение audio+video, Блок 4.4)
    assembled --> qa_pending: отправлено на человеческое ревью
    qa_pending --> published: cnt_qa_reviews.verdict=approved (§1.10, инвариант §8.b)
    qa_pending --> rejected: verdict=rejected (переделка с начала — decomposed)
    qa_pending --> qa_pending: verdict=needs_rework (частичная переделка — возврат к
                                конкретной джобе/сцене, не всему модулю)
    rejected --> decomposed: перезапуск конвейера (новая version cnt_scripts)
    published --> archived: снят с публикации (deprecated, не удаление)
```

**Обязательное правило:** ни один переход НЕ пропускает предыдущий (нельзя
`generating→published` напрямую) — каждая ступень обязана оставить артефакт
(`cnt_scripts`/`vid_storyboards`/`vid_assets`/`cnt_qa_reviews`) для аудита
производства (аналог трассируемости `ai_tasks` DP-06). Откат `qa_pending→
rejected→decomposed` создаёт НОВУЮ `version` сценария (append, не перезапись —
паттерн `jrn_marks.corrects_mark_id`/`kb_entries.version`), сохраняя историю
неудачной попытки.

## 4. Provider-абстракция

`vid_generation_jobs.provider_adapter` — строковый идентификатор ВНУТРЕННЕГО
адаптера (интерфейс уровня кода: `VideoGenAdapter`/`TtsAdapter`), не имя
вендора, зашитое в структуру схемы. R-07 §A.1/A.3 фиксирует несколько
взаимозаменяемых провайдеров (Kling/Runway/Veo для видео; ElevenLabs/Yandex
SpeechKit/Cartesia для TTS, R-06 §c) — таблица нейтральна: смена вендора =
новое значение `provider_adapter` + конфиг адаптера (реализация), НЕ миграция
схемы. Выбор конкретного адаптера на джобу — конфигурация запуска (per
`job_type`, возможна настройка `content.default_video_provider`/`content.
default_tts_provider`, §9 — не хардкод, D16), не решается дизайном здесь
(Scope Excluded — «реальный выбор вендора»).

## 5. Human-QA/модерация-гейт

`cnt_qa_reviews` (§1.10) — единственная точка допуска к `published`. Ревьюер
проверяет: (a) соответствие сценарию/раскадровке (нет расхождений генерации),
(b) `consistency_ok` — персонаж/палитра/тон совпадают с `style_profile` курса
на протяжении всего модуля (§7), (c) отсутствие недопустимого контента (тот же
class проверки, что и `11_EVAL_SAFETY.md` output-фильтры для `tutor`/
`recommendations` — child-safety принцип переиспользуется, не новый). Гейт
обязателен для КАЖДОГО модуля независимо от `kb_entries.legal_status` источника
(легальный гейт §6.a `13_KNOWLEDGE_BASE.md` и модерация-гейт здесь —
НЕЗАВИСИМЫЕ условия, оба должны пройти: не более снисходительный, чем более
строгий, аналог §6.d `13_KNOWLEDGE_BASE.md` «override не обходит»).

## 6. Себестоимость/кредиты — крючки на `ai_tasks`

Implementation Rules: «каждая генерация — `ai_tasks`-запись… не отдельный
биллинг-путь». Новые `ai_agents.code`-кандидаты (additive enum-значения, §9) —
по одному на класс задачи пайплайна, ставки цен (`credit_price`) — Scope
Excluded (P7.7), здесь фиксируются ТОЛЬКО точки списания:

| Джоба (`job_type`) | Кандидат `ai_agents.code` | Что списывается | Вход R-07 |
|:--|:--|:--|:--|
| декомпозиция/сценарий (не async-джоба, отдельный агент-вызов до `vid_generation_jobs`) | `content_script_writer` | 1 вызов LLM на сценарий модуля | §B (методология токен-расчёта) |
| `video_gen` | `content_video_gen` | video-gen провайдер, оплата по сцене/клипу | §A.1/A.2 (baseline $/сек + Lean/Standard/Enterprise сценарии) |
| `tts` | `content_tts_gen` | TTS/voice-clone провайдер | §A.2 (компонент TTS/аудио в полной себестоимости минуты) |
| `consistency_check` | `content_consistency_check` | доп. проверка (LLM-judge/vision-модель на кадрах) | §A.3 (техники консистентности — часть full pipeline cost) |
| `assembly` | `content_assembly` | оркестрация/рендер-инфра (обычно дешёвый компute-этап, не отдельная нейросеть) | §A.2 (инфра-компонент) |

Каждая строка `vid_generation_jobs.ai_task_id` → `ai_tasks(agent_code=...,
credits_cost=...)` — списание при `completed` (паттерн DP-07 §2.1
CreditLedgerService, атомарная транзакция), `credits_cost` estimate = `ai_
agents.credit_price` (значение — P7.7). **Амортизация — не поле схемы, а
следствие связи `cnt_courses.kb_entry_id`:** себестоимость производства (сумма
`ai_tasks.credits_cost` по всем джобам модулей курса) единожды понесена курсом,
дальнейшие просмотры учениками НЕ порождают новых `ai_tasks` пайплайна
(потребление видео — отдельный, дешёвый путь чтения `vid_assets`, не
генерация) — прямая реализация амортизационной модели R-07 §A.4 (`себестоимость_
на_просмотр = производство / просмотры`), P7.7 переводит это в кредитную цену
показа.

**Приоритизация продакшна (R-07 §A.4, прямой вход):** очередь производства
ДОЛЖНА (настройка, не хардкод, `content.production_priority_scope`, §9)
приоритизировать модули, чей `cnt_courses.kb_entry_id` резолвится на
платформенный/региональный (широкий охват) уровень `kb_`, перед school-override
курсами — экономический аргумент из R-07 (570–10 944 ₽/просмотр на школьном
уровне против 2.3–109 ₽/просмотр на дефолт-уровне), не блокирующее правило
(школа вправе заказать свой курс, но не первой в очереди по умолчанию).

## 7. Консистентность (Блок 4.3)

`cnt_style_profiles` (§1.1) — единая точка правды персонажа/палитры/тона/
голоса на весь курс (переиспользуется, FK, не копипаст промптов в каждую
джобу — Code Guidance). Техника-дефолт 2026 (R-07 §A.3) — character sheets
(`character_sheet_ref`), НЕ LoRA (LoRA — опция для «флагманских» персонажей с
большим переиспользованием, кандидат-note, не отдельное поле схемы — решается
конфигом адаптера при генерации). `locked_at` фиксирует момент разовой
стоимости лока (745–3807 ₽/персонаж, R-07) — амортизируется по всем модулям
курса/дисциплины, использующим тот же `style_profile_id`. Проверка
консистентности между сгенерированными сценами/модулями — джоба `job_type=
consistency_check` (§6) + финальная сверка человеком `cnt_qa_reviews.
consistency_ok` (§5) — двухслойная проверка (авто + человек), не только одна.

## 8. Инварианты

Локальные (нумерация сквозного списка `02_DATA_MODEL.md §5` продолжается ТОЛЬКО
при консолидации P7.8, паттерн `13_KNOWLEDGE_BASE.md §6`):

**a. Единство биллинга.** Ни одна async-джоба `vid_generation_jobs` не
существует без связанного `ai_tasks` (`ai_task_id` NOT NULL) — не может
возникнуть биллинг-путь в обход ledger (паттерн инв. 41 DP-06, реаффирм).

**b. Модерация обязательна перед публикацией.** `cnt_modules.status` не может
перейти в `published` без `cnt_qa_reviews` со `verdict=approved` — enforce в
сервисе перехода FSM (код, не БД-констрейнт, паттерн других доменных
инвариантов), child-safety-инвариант аналог §6.c `13_KNOWLEDGE_BASE.md`.

**c. Консистентность через `style_profile`, не промпт-копипаст.** Любая
генерационная джоба (`video_gen`/`tts`) модуля обязана резолвить `style_
profile_id` через `cnt_courses` (module→course→style_profile) — джоба без
доступного style profile не может стартовать (guard при постановке в очередь).

**d. Последовательность FSM не пропускается.** Переход `cnt_modules.status`
возможен только на соседний статус диаграммы §3 (нет прыжка через ступень) —
enforce в сервисе перехода (StateMachine-паттерн, §3).

**e. Легальный гейт `kb_` наследуется, не переизобретается.** Курс, чей `kb_
entry_id` не прошёл легальный гейт публикации (§6.a `13_KNOWLEDGE_BASE.md`:
`kb_sources.legal_status != approved` для `source_type ∈ {soviet_textbook, modern_textbook, hybrid}`, P15.1/D134) не может
производиться в `published`-курс — сервис постановки в продакшн проверяет
`kb_entries.status=published` источника ДО перевода `cnt_modules` в
`qa_pending` (двойной гейт — легальность источника методики + модерация
самого видео, независимые условия, оба обязательны).

## 9. Schema-delta для P7.8 (локальный сбор)

Новые таблицы (все additive-only, D3):

| Таблица | Волна-кандидат | Зависит от |
|:--|:--|:--|
| `cnt_style_profiles` `(P7 D-6)` | новая (после kb_-волны) | `users`, `att_files` (as-is) |
| `cnt_templates` `(P7 D-7)` | та же волна | — |
| `cnt_courses` `(P7 D-8)` | после `cnt_style_profiles`+kb_-волны | `kb_entries` (P7 D-3), `edu_disciplines` (as-is), `cnt_style_profiles` |
| `cnt_modules` `(P7 D-9)` | после `cnt_courses` | `cnt_courses` |
| `cnt_scripts` `(P7 D-10)` | после `cnt_modules`+`cnt_templates` | `cnt_modules`, `cnt_templates`, `users`, `ai_tasks` (as-is) |
| `vid_storyboards` `(P7 D-11)` | после `cnt_scripts` | `cnt_modules`, `cnt_scripts`, `users`, `ai_tasks` |
| `vid_scenes` `(P7 D-12)` | после `vid_storyboards` | `vid_storyboards`, `att_files` |
| `vid_generation_jobs` `(P7 D-13)` | после `vid_scenes` | `cnt_modules`, `vid_scenes`, `ai_tasks`, `vid_assets` (циклическая FK-очерёдность: `output_asset_id` создаётся nullable, наполняется после того как `vid_assets`-строка появится — паттерн отложенного FK, как `kb_pretraining_completions.video_ref`) |
| `vid_assets` `(P7 D-14)` | параллельно `vid_generation_jobs` (взаимная ссылка) | `cnt_modules`, `vid_scenes`, `vid_generation_jobs` |
| `cnt_qa_reviews` `(P7 D-15)` | после `cnt_modules` | `cnt_modules`, `users` |

Новые `ai_agents.code`-кандидаты (enum-значения, additive, §6): `content_
script_writer`, `content_video_gen`, `content_tts_gen`, `content_consistency_
check`, `content_assembly` — регистрируются P7.8 как seed-строки `ai_agents`
(цены `credit_price` — P7.7, Scope Excluded здесь).

Новые `set_`-ключи (кандидаты, регистрируются P7.8 в `02_DATA_MODEL.md §3.12`):
`content.template_rotation_window` (category=content, int, дефолт-кандидат 5,
§2) · `content.default_video_provider` / `content.default_tts_provider`
(category=content, string, дефолт — реализация, §4) · `content.production_
priority_scope` (category=content, enum(platform_first/fifo), дефолт-кандидат
`platform_first`, §6).

Флаг на финальный аудит программы (паттерн P5.4/D24/§7 `13_KNOWLEDGE_BASE.md`):
циклическая ссылка `vid_generation_jobs.output_asset_id ↔ vid_assets.
generation_job_id` (§9 таблица) требует явной проверки на реализации (порядок
создания строк в одной транзакции/двухфазная запись) — не архитектурный порок,
но нетривиальная деталь миграции, кандидат на отдельное внимание P8/финального
аудита.

## Открытые вопросы

1. **Диапазон 10–30 шаблонов** (Блок 2.5) — точное целевое число не
   специфицируется дизайном (продуктовое решение по объёму продакшна, не
   архитектурное); `cnt_templates` не ограничивает количество.
2. **`content.template_rotation_window` дефолт (5)** — обоснованный
   архитектурный старт (маленькое окно для нешироких библиотек шаблонов на
   старте продукта), не измеренный retention-эксперимент — тюнинг на пилоте.
3. **LoRA vs character sheets — порог перехода** («флагманский» персонаж) —
   решается конфигом адаптера на реализации, не полем схемы (R-07 §A.3 не
   даёт точного порога переиспользования).
4. **`content.production_priority_scope` — жёсткость приоритета** (мягкая
   очередь vs полная блокировка school-курсов до исчерпания дефолт-уровня) —
   продуктовый вопрос, не архитектурный (экономический аргумент §6 не
   диктует степень жёсткости).
5. **Циклическая FK `vid_generation_jobs`↔`vid_assets`** (§9) — техника
   реализации (nullable + отложенное заполнение vs junction-таблица) — не
   решается на уровне дизайна, флаг на аудит.

## Источники

- `05-Projects/01-Products/Edufy/plans/EDUFY-2/artifacts/edufy-additional.md` (Блоки 2–4)
- `05-Projects/01-Products/Edufy/plans/EDUFY-2/20_research/R-07_video-pipeline-costs.md` (§A целиком)
- `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/13_KNOWLEDGE_BASE.md` (домен `kb_`, §2 резолюция, §4
  RAG-vs-инъекция, §6 инварианты a/c/d, §7 schema-delta паттерн)
- `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-07_billing-credits.md` (§2.1
  CreditLedgerService, §3 as-is минимальность делт)
- `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/11_EVAL_SAFETY.md` (§2 output-фильтры, child-safety
  принцип)
- `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md` (§0 конвенции, §1 as-is `lsn_media`/
  `ai_tasks`/`ai_agents`/`bil_`, §3.10/§3.11/§3.12)
- `plans/archive/EDUFY/plan.md [removed from tree 2026-10-10]` (§2 Execution Rules — D3/D16/D22/D24)
