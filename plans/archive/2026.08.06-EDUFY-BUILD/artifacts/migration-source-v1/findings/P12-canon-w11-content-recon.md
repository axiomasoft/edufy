# P12 — разведка канона W11: контент-движок cnt_/vid_ (READ-ONLY, 2026-08-07)

Источники (полностью прочитаны): `docs/03_Dev/Database_Schema (Edufy).md` §0 (40–96), §9 (2759–2997) + §11 (3007–3025) + Completion Notes (3080–3115); `docs/03_Dev/Content_Engine.md` (1–1151, целиком); `plans/EDUFY-2/root/10_design/14_CONTENT_PIPELINE.md` (1–429, целиком); `plans/EDUFY-2/20_research/R-06_realtime-video.md`, `R-07_video-pipeline-costs.md`, `R-08_content-legal.md` (целиком); `docs/03_Dev/Legal_Compliance.md` (grep); `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md` (grep); широкий grep по `docs/03_Dev/**` и `plans/EDUFY-2/root/**`.

---

## §A. Носители данных

**Важнейший факт: `Database_Schema (Edufy).md` §9.1 НЕ содержит колонок** — это только реестр «таблица → зависимости» для топологии. Сам документ это признаёт:

> «Единый append P7 (D25/D26/D27) — сбор ВСЕХ `(P7 D-x)`-дельт... Полные DDL — в доках 13–15 §1 (не редизайн, только консолидация); здесь — реестр для топологии/аудита.» (`docs/03_Dev/Database_Schema (Edufy).md:2761-2765`)

и в Completion Notes P6.2:

> «§9 (волна W9 контент-движок, `kb_`/`cnt_`/`vid_`, 14 таблиц) НЕ развёрнута в столбцовый формат — полные DDL находятся в `13_KNOWLEDGE_BASE.md`/`14_CONTENT_PIPELINE.md`/`15_REALTIME_TUTOR.md` §1... §9 сама себя декларирует «реестром для топологии/аудита» (не полным DDL)» (`docs/03_Dev/Database_Schema (Edufy).md:3090-3096`)

Значит фактический источник состава колонок — `docs/03_Dev/Content_Engine.md` (консолидированная копия) и `plans/EDUFY-2/root/10_design/14_CONTENT_PIPELINE.md` (первоисточник P7.5). Оба текста идентичны по составу полей (расхождение — только опечатка, см. §I W11-7). Ниже — выписка из `Content_Engine.md` с параллельной ссылкой на `14_CONTENT_PIPELINE.md`.

Нотация канона (`Content_Engine.md:422-423`): «`колонка тип` · `?` = nullable · `→ таблица` = FK · `=x` = default · `ts` = timestamps. `id uuid PK` у всех таблиц.»

### `cnt_style_profiles` `(P7 D-6)` — `Content_Engine.md:431-444` (= `14_CONTENT_PIPELINE.md:57-70`)

> «`title str(255) · description text? · character_sheet_ref uuid? → att_files (референс-листы персонажа — техника-дефолт R-07 §A.3, character sheets, не LoRA) · palette jsonb? (цветовая схема/стилистика графики) · voice_profile_ref str(255)? (провайдер-нейтральная ссылка на голосовой профиль/voice-id TTS — само значение живёт вне схемы, у провайдера) · tone str(100)? (эмоциональный тон/тембр, Блок 4.3) · locked_at ts? (момент фиксации character-lock — R-07 §A.3: разовая стоимость ≈745–3807 ₽/персонаж, амортизируется через эту сущность) · created_by → users · ts`»

PK: `id uuid`. FK: `character_sheet_ref? → att_files`, `created_by → users`. Unique/index: не указаны.

### `cnt_templates` `(P7 D-7)` — `Content_Engine.md:446-458` (= `14_CONTENT_PIPELINE.md:72-84`)

> «`template_key str(60) unique · title str(255) · structure jsonb (типовая структура сценария — беаты: hook/main-adaptation/dramatic-frame, Блок 2.3, поля свободные per шаблон) · style_tags jsonb? (клиффхэнгер/динамичная смена планов/интерактив — Блок 2.2, для отбора под возраст/дисциплину) · target_age_min smallint? (0–18) · target_age_max smallint? (0–18) · is_active bool=true · ts`»

PK: `id uuid`. FK: нет. Unique: `template_key`.

### `cnt_courses` `(P7 D-8)` — `Content_Engine.md:460-475` (= `14_CONTENT_PIPELINE.md:86-101`)

> «`kb_entry_id → kb_entries · discipline_id? → edu_disciplines (денорм для запросов, дублирует `kb_topics.discipline_id` через `kb_entry_id→kb_topics`) · title str(255) · style_profile_id → cnt_style_profiles · status str(20)=draft (draft/in_production/published/archived) · ts`»

PK: `id uuid`. FK: `kb_entry_id → kb_entries`, `discipline_id? → edu_disciplines`, `style_profile_id → cnt_style_profiles`. Комментарий канона (архитектурное решение): курс ссылается на КОНКРЕТНЫЙ `kb_entries`, не на `kb_topics`, чтобы переиспользовать scope-резолюцию `kb_` без дублирования scope-полей на `cnt_courses` (`Content_Engine.md:462-470`). Нет `school_id` — намеренно (scope наследуется через `kb_entry_id`).

### `cnt_modules` `(P7 D-9)` — `Content_Engine.md:477-487` (= `14_CONTENT_PIPELINE.md:103-113`)

> «`course_id → cnt_courses · sequence smallint · title str(255) · summary text? · target_duration_minutes smallint (10–18, Блок 3.2, constraint на уровне приложения) · status str(25)=decomposed (decomposed/scripted/storyboarded/generating/consistency_checked/assembled/qa_pending/published/rejected/archived — FSM §3) · ts`»
> `unique(course_id, sequence)`

PK: `id uuid`. FK: `course_id → cnt_courses`. Unique: `(course_id, sequence)`.

### `cnt_scripts` `(P7 D-10)` — `Content_Engine.md:489-500` (= `14_CONTENT_PIPELINE.md:115-126`)

> «`module_id → cnt_modules · template_id → cnt_templates (выбран ротацией, §2) · version int=1 · visual_stream text (что происходит на экране по времени — действия/графика/анимация/локации, Блок 3.3) · audio_stream text (полный текст закадрового голоса + интонации/паузы, Блок 3.3) · status str(15)=draft (draft/approved) · approved_by? → users · ai_task_id? → ai_tasks (агент-генератор сценария, §6) · ts`»
> `unique(module_id, version)`

PK: `id uuid`. FK: `module_id → cnt_modules`, `template_id → cnt_templates`, `approved_by? → users`, `ai_task_id? → ai_tasks`. Unique: `(module_id, version)`.

### `vid_storyboards` `(P7 D-11)` — `Content_Engine.md:502-509` (= `14_CONTENT_PIPELINE.md:128-135`)

> «`module_id → cnt_modules · script_id → cnt_scripts · ai_task_id? → ai_tasks · status str(15)=draft (draft/approved) · approved_by? → users · ts`»
> `unique(module_id, script_id)`

PK: `id uuid`. FK: `module_id → cnt_modules`, `script_id → cnt_scripts`, `ai_task_id? → ai_tasks`, `approved_by? → users`. Unique: `(module_id, script_id)`.

### `vid_scenes` `(P7 D-12)` — `Content_Engine.md:511-517` (= `14_CONTENT_PIPELINE.md:137-143`)

> «`storyboard_id → vid_storyboards · sequence smallint · description text (композиция/ракурс/ключевые визуальные элементы плана, Блок 4.1) · duration_seconds smallint? · reference_image_ref uuid? → att_files (референс кадра для консистентности сцены) · ts`»
> `unique(storyboard_id, sequence)`

PK: `id uuid`. FK: `storyboard_id → vid_storyboards`, `reference_image_ref? → att_files`. Unique: `(storyboard_id, sequence)`.

### `vid_generation_jobs` `(P7 D-13)` — `Content_Engine.md:519-535` (= `14_CONTENT_PIPELINE.md:145-161`)

> «`module_id → cnt_modules · scene_id? → vid_scenes (NULL = джоба на весь модуль — итоговая TTS-дорожка/сборка/consistency-check, не привязана к одной сцене) · job_type str(20) (video_gen/tts/consistency_check/assembly) · provider_adapter str(40) (имя ВНУТРЕННЕГО адаптера — «kling»/«veo»/«elevenlabs»/«yandex_speechkit» и т.п. как СТРОКОВОЕ значение поля, не имя вендора, зашитое в схему/структуру таблицы — таблица нейтральна к вендору, §4) · status str(15)=queued (queued/running/succeeded/failed/retrying) · attempt smallint=1 · ai_task_id → ai_tasks · output_asset_id? → vid_assets · error text? · started_at ts? · finished_at ts? · ts`»
> `index(module_id, status) · index(job_type, status)`

PK: `id uuid`. FK: `module_id → cnt_modules`, `scene_id? → vid_scenes`, `ai_task_id → ai_tasks` (NOT NULL — инвариант 63), `output_asset_id? → vid_assets` (циклическая, см. §B). Индексы: `(module_id, status)`, `(job_type, status)`.

### `vid_assets` `(P7 D-14)` — `Content_Engine.md:537-546` (= `14_CONTENT_PIPELINE.md:163-173`)

> «`module_id → cnt_modules · scene_id? → vid_scenes (NULL = ассет уровня модуля — финальный рендер/сведённая аудиодорожка) · asset_type str(20) (video_clip/audio_track/final_render) · storage_ref str(500) (ключ/URL объектного хранилища) · duration_seconds smallint? · mime_type str(100)? · generation_job_id → vid_generation_jobs · ts`»
> `index(module_id, asset_type)`

PK: `id uuid`. FK: `module_id → cnt_modules`, `scene_id? → vid_scenes`, `generation_job_id → vid_generation_jobs` (циклическая с предыдущей таблицей, см. §B). Индекс: `(module_id, asset_type)`.

### `cnt_qa_reviews` `(P7 D-15)` — `Content_Engine.md:548-556` (= `14_CONTENT_PIPELINE.md:175-183`)

> «`module_id → cnt_modules unique · reviewed_by → users · verdict str(15) (approved/rejected/needs_rework) · consistency_ok bool (сверка со style_profile — §7) · notes text? · reviewed_at ts · ts`»

PK: `id uuid`. FK: `module_id → cnt_modules` (unique — один ревью на модуль), `reviewed_by → users`. Комментарий: единственная точка допуска `cnt_modules.status` в `published` (инвариант 64).

**Итого 10 таблиц** `cnt_`/`vid_` (плюс отдельно 4 таблицы `kb_` — вне периметра P12, забраны фазой P11).

### §9.2 Additive-колонки (`Database_Schema (Edufy).md:2807-2814`)

Дословная таблица (только строка `idt_consents` относится к периметру W11 напрямую — реальный `ai_video_biometric`-контур; строки `ai_sessions.kb_topic_id` и `ai_agents code=tutor_realtime_media` относятся к real-time tutor, additive-контуру над W11/W7, не отдельной волне):

| Таблица | Колонка/значение | Источник |
|:--|:--|:--|
| `ai_sessions` | `kb_topic_id uuid? → kb_topics` | `(P7 D-5)`, `13_KNOWLEDGE_BASE.md` §7 |
| `ai_sessions` | `realtime_media_mode str(20)? (hybrid/avatar_stream/library_assist/audio_only)` | `(P7 D-16)`, `15_REALTIME_TUTOR.md` §9 |
| `ai_agents` | новое `code`-значение `tutor_realtime_media` | `(P7 D-17)`, `15_REALTIME_TUTOR.md` §9 |
| `idt_consents` | новое допустимое значение `consent_type = ai_video_biometric` (domain-словарь, не DDL) | `(P7 D-18)`, `15_REALTIME_TUTOR.md` §7/§9, закрывает R-08 §c Pending Work |

**Ключевое отрицательное наблюдение** (развёрнуто в §I/§J): в этом реестре additive-колонок **нет** записи о FK `kb_pretraining_completions.video_ref → vid_assets`, хотя дизайн-документ явно обещает такую доработку (см. §I W11-2).

---

## §B. Циклическая FK

Дословно, `Database_Schema (Edufy).md:2944-2946` (§9.9 п.1, флаг на финальный аудит):

> «1. Циклическая FK `vid_generation_jobs.output_asset_id ↔ vid_assets. generation_job_id` — порядок создания строк в одной транзакции/ двухфазная запись (реализационная деталь, не архитектурный порок).»

Параллельная формулировка в §9.1 (`Database_Schema (Edufy).md:2799`):

> «`vid_generation_jobs` `(P7 D-13)` | `cnt_modules`, `vid_scenes`, `ai_tasks`, `vid_assets` (циклическая FK-очерёдность — `output_asset_id` nullable, заполняется после создания строки `vid_assets`; флаг на финальный аудит, см. §9.9)»

И в §9.7 топологической проверке (`Database_Schema (Edufy).md:2924-2927`):

> «`vid_generation_jobs`↔`vid_assets` — циклическая (флаг §9.9, не топологический разрыв — обе таблицы одной волны W11, порядок строк внутри транзакции — деталь реализации) ✅»

Первоисточник в `Content_Engine.md:740` (таблица schema-delta §9):

> «`vid_generation_jobs` `(P7 D-13)` | после `vid_scenes` | `cnt_modules`, `vid_scenes`, `ai_tasks`, `vid_assets` (циклическая FK-очерёдность: `output_asset_id` создаётся nullable, наполняется после того как `vid_assets`-строка появится — паттерн отложенного FK, как `kb_pretraining_completions.video_ref`)»

**Что канон ПРЕДПИСЫВАЕТ:** `output_asset_id` на `vid_generation_jobs` — nullable, заполняется ПОСЛЕ появления строки `vid_assets` (в отличие от `vid_assets.generation_job_id`, которая, судя по DDL §A, объявлена NOT NULL — `generation_job_id → vid_generation_jobs` без `?`). Порядок создания строк в транзакции — «реализационная деталь, не решается на уровне дизайна» (`Content_Engine.md:777-779`, открытый вопрос №5 пайплайна). **DEFERRABLE-констрейнт канон НЕ упоминает нигде** (см. §J) — единственная явно названная техника: «nullable + отложенное заполнение vs junction-таблица» (`Content_Engine.md:778`), решение не принято дизайном.

`03_FOUNDER_DECISIONS.md:75-81` подтверждает статус открытого флага:

> «Флаги накоплены P7 (append-only домен `kb_`/`cnt_`/`vid_`, новая целина...» / строка №1: «Циклическая FK `vid_generation_jobs.output_asset_id ↔ vid_assets.generation_job_id` — порядок создания строк в одной транзакции/двухфазная запись | Финальный аудит EDUFY / реализация EDUFY-VIDEO | Не блокирует дизайн | Реализацию до решения паттерна записи (Ф3)»

---

## §C. Регуляторные поля

**Главный результат: в DDL `cnt_`/`vid_` (§A) НЕТ ни одного поля возрастной категории/знака информационной продукции, ни поля-флага AI-generated, ни таблицы/полей журнала генераций.** Ни в `cnt_courses`, ни в `cnt_modules`, ни в `vid_assets`, ни в `cnt_qa_reviews`.

При этом roadmap **утверждает обратное** — что эти поля «уже в дизайне P7.5»:

`plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md:133`:
> «W11 | `cnt_`/`vid_` (доки 14/§9.1) | Batch-пайплайн видео-курсов: генерация поверх `kb_entries` (W10) + `ai_tasks` (W7); human-QA-гейт перед `published` (инвариант P7.5 = доказательство творческого вклада L4); **обязательные поля возрастной категории/знака (L8) и AI-маркировки (L5); журнал генераций (prompt-лог/версия модели)**»

`01_IMPL_ROADMAP.md:164`:
> «G5 — возрастная классификация видео | R-08 L8, 436-ФЗ ст. 5/11 | публикация любой единицы `vid_`/`cnt_` без возрастной категории + знака информационной продукции (**обязательные поля — уже в дизайне P7.5**) | batch-производство до публикации»

`01_IMPL_ROADMAP.md:165`:
> «G6 — маркировка AI-контента | R-08 L5, проект ФЗ об ИИ (`[UNVERIFIED]` дата/ставки) | не блокирует 2026; превентивное требование Ф3: **флаг «AI-generated» + маркировка в плеере + журнал генераций закладываются в W11 сразу** | Ф1/Ф2»

`01_IMPL_ROADMAP.md:209-210`:
> «Контент-продакшн | ≥1 полный видео-курс (предмет×класс) через batch-пайплайн | `cnt_`/`vid_` published-единицы»
> «Human-QA + правовая обвязка | 100% published: QA-гейт пройден, возрастная категория (G5), AI-маркировка (G6), журнал генераций (L4) | обязательные поля/статусы `vid_`»

Это прямое противоречие фактическому DDL — детализировано как **W11-3** в §I.

**Кто должен заполнять/процесс:** канон нигде не описывает процесс, т.к. поля физически отсутствуют. Требование сформулировано только на уровне research (`R-08_content-legal.md`, §D и Реестр рисков L5/L8, см. §H) и roadmap-обещания, но не транслировано в дизайн-документ.

**Что касается AI video biometric consent** (регуляторное поле, которое РЕАЛЬНО есть в схеме, но относится к real-time tutor, не к batch cnt_/vid_): `idt_consents.consent_type = ai_video_biometric` — additive-значение enum на as-is таблице (`Content_Engine.md:1028-1032`, `Database_Schema (Edufy).md:2814`). Инвариант применения — §8.e Content_Engine.md (см. §E, инв. 72).

---

## §D. Batch-пайплайн

### FSM-диаграмма (дословно, `Content_Engine.md:597-614`, идентична `14_CONTENT_PIPELINE.md:228-245`):

```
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

**Артефакты на каждой стадии** (дословно, `Content_Engine.md:616-622`):

> «**Обязательное правило:** ни один переход НЕ пропускает предыдущий (нельзя `generating→published` напрямую) — каждая ступень обязана оставить артефакт (`cnt_scripts`/`vid_storyboards`/`vid_assets`/`cnt_qa_reviews`) для аудита производства (аналог трассируемости `ai_tasks` DP-06). Откат `qa_pending→rejected→decomposed` создаёт НОВУЮ `version` сценария (append, не перезапись — паттерн `jrn_marks.corrects_mark_id`/`kb_entries.version`), сохраняя историю неудачной попытки.»

Соответствие «шаблон → сценарий → раскадровка → генерация(video+tts) → consistency-check → сборка → human-QA → публикация»: decompose (Блок 3.1) → `cnt_scripts` (сценарий, Блок 3.3–3.4, визуальный+аудио поток раздельно) → `vid_storyboards`+`vid_scenes` (раскадровка, Блок 4.1) → `vid_generation_jobs` типов `video_gen`/`tts` → `consistency_check`-джоба → `assembly`-джоба (сведение audio+video, Блок 4.4) → `cnt_qa_reviews` (human-QA) → `published`.

### Human-QA гейт — что проверяет (дословно, `Content_Engine.md:636-646` = `14_CONTENT_PIPELINE.md:268-279`):

> «`cnt_qa_reviews` (§1.10) — единственная точка допуска к `published`. Ревьюер проверяет: (a) соответствие сценарию/раскадровке (нет расхождений генерации), (b) `consistency_ok` — персонаж/палитра/тон совпадают с `style_profile` курса на протяжении всего модуля (§7), (c) отсутствие недопустимого контента (тот же class проверки, что и [[Eval_Design]] output-фильтры для `tutor`/`recommendations` — child-safety принцип переиспользуется, не новый). Гейт обязателен для КАЖДОГО модуля независимо от `kb_entries.legal_status` источника (легальный гейт §6.a «База знаний» выше и модерация-гейт здесь — НЕЗАВИСИМЫЕ условия, оба должны пройти).»

### При отказе QA (verdict=rejected):

> «`qa_pending --> rejected: verdict=rejected (переделка с начала — decomposed)`» и «`rejected --> decomposed: перезапуск конвейера (новая version cnt_scripts)`» (диаграмма выше). При `needs_rework`: «`qa_pending --> qa_pending: verdict=needs_rework (частичная переделка — возврат к конкретной джобе/сцене, не всему модулю)`».

### Роль `ai_tasks` / участвующие `ai_agents.code` (дословно, таблица `Content_Engine.md:655-661` = `14_CONTENT_PIPELINE.md:288-294`):

| Джоба (`job_type`) | Кандидат `ai_agents.code` | Что списывается | Вход R-07 |
|:--|:--|:--|:--|
| декомпозиция/сценарий (не async-джоба) | `content_script_writer` | 1 вызов LLM на сценарий модуля | §B |
| `video_gen` | `content_video_gen` | video-gen провайдер, оплата по сцене/клипу | §A.1/A.2 |
| `tts` | `content_tts_gen` | TTS/voice-clone провайдер | §A.2 |
| `consistency_check` | `content_consistency_check` | доп. проверка (LLM-judge/vision-модель на кадрах) | §A.3 |
| `assembly` | `content_assembly` | оркестрация/рендер-инфра | §A.2 |

Списание (дословно, `Content_Engine.md:663-666`):

> «Каждая строка `vid_generation_jobs.ai_task_id` → `ai_tasks(agent_code=..., credits_cost=...)` — списание при `completed` (паттерн DP-07 §2.1 CreditLedgerService, атомарная транзакция), `credits_cost` estimate = `ai_agents.credit_price` (значение — [[Монетизация]]).»

Амортизация (ключевой аргумент R-07, дословно `Content_Engine.md:666-672`):

> «**Амортизация — не поле схемы, а следствие связи `cnt_courses.kb_entry_id`:** себестоимость производства (сумма `ai_tasks.credits_cost` по всем джобам модулей курса) единожды понесена курсом, дальнейшие просмотры учениками НЕ порождают новых `ai_tasks` пайплайна (потребление видео — отдельный, дешёвый путь чтения `vid_assets`, не генерация)»

Шаблон-ротация (антипривыкание, дословно `Content_Engine.md:564-587`, кратко): сервис выбора шаблона при `decomposed→scripted` берёт `cnt_templates(is_active=true)` по возрасту, исключает последние N (`content.template_rotation_window`, дефолт-кандидат 5) использованных в дисциплине шаблонов из `cnt_scripts`, при пустом множестве окно схлопывается до минимум 1, выбор псевдослучайный с per-дисциплина seed (детерминированный). «Учёт использования — читается из `cnt_scripts`... отдельная таблица логов не нужна (YAGNI)» (`Content_Engine.md:586-587`).

---

## §E. Инварианты 59–73

Дословный реестр из `Database_Schema (Edufy).md:2850-2913` (сквозная нумерация, продолжение §5, «последний присвоенный номер — 58, DP-08», `2852`).

**`kb_` (волна W10, уже забрана фазой P11) — 59, 60, 61, 62:**

> «59. Легальный гейт публикации `kb_entries`: `kb_entries.status` не может перейти в `published`, если связанный `kb_sources.source_type = soviet_textbook` и `kb_sources.legal_status != approved` (R-08 L1/L3; enforce в коде, не БД-констрейнтом).»
> «60. Сократ-инвариант уровня 2 (платформенный, аналог D13/`jrn_marks`): агент `tutor` в режиме уровня 2 не формулирует готовое пошаговое решение — только наводящие вопросы (enforcement-адресат — `11_EVAL_SAFETY.md`, здесь декларация).»
> «61. Модерация перед публикацией: `kb_entries.status=published` требует заполненных `moderated_by`+`moderated_at` — контент, читаемый детьми через AI, не публикуется без ревью, даже если создан администратором школы.»
> «62. Override не обходит 59–61: переопределение на уровне класса/школы проходит те же гейты (легальность источника + модерация), что и платформенный дефолт.»

**`cnt_`/`vid_` (периметр P12) — 63, 64, 65, 66, 67:**

> «63. Единство биллинга: ни одна `vid_generation_jobs` не существует без связанного `ai_tasks` (`ai_task_id` NOT NULL) — паттерн инв. 41 (DP-06).»
> «64. Модерация обязательна перед публикацией: `cnt_modules.status` не переходит в `published` без `cnt_qa_reviews` со `verdict=approved` (enforce в сервисе FSM-перехода, child-safety-инвариант, аналог инв. 61).»
> «65. Консистентность через `style_profile`: любая генерационная джоба (`video_gen`/`tts`) обязана резолвить `style_profile_id` через `cnt_courses` — джоба без доступного style profile не стартует.»
> «66. Последовательность FSM не пропускается: переход `cnt_modules.status` возможен только на соседний статус диаграммы (§9.1 `14_CONTENT_PIPELINE.md` §3) — enforce в сервисе перехода.»
> «67. Легальный гейт `kb_` наследуется: курс, чей `kb_entry_id` не прошёл легальный гейт публикации (инв. 59), не может производиться в `published`-курс — двойной гейт (легальность источника + модерация видео), оба обязательны независимо.»

**Enforcement-адресат для 63–67:** явно назван код — «enforce в коде/сервисе FSM-перехода», не БД-констрейнт (кроме 63, где отсылка к «инв. 41 DP-06», паттерн уже применённый к `ai_tasks`). Дублирующий (первичный) источник — `Content_Engine.md:701-725` §8 a–e (буквально те же формулировки без номеров, только буквенные a–e).

**Real-time tutor (additive, вне периметра `cnt_`/`vid_` таблиц, но затрагивает `vid_assets` как fallback-библиотеку) — 68–73:**

> «68. Аудио-приоритет деградации... 69. Единство биллинга... 70. Сократ-инвариант наследуется... 71. Лестница деградации не пропускает ступени... 72. Биометрическое согласие — потолок на старте: сессия не стартует выше `library_assist`, если `idt_consents(consent_type=ai_video_biometric)` не подтверждено... 73. Полный live-generative-video не реализуется...» (`Database_Schema (Edufy).md:2894-2913`, дословно см. §9.6 выше).

---

## §F. Ключи `set_` и enum'ы

### §9.4 `set_`-ключи (дословная таблица, `Database_Schema (Edufy).md:2826-2834`):

| key | category | тип | дефолт | уровни | источник |
|:--|:--|:--|:--|:--|:--|
| kb.pretraining_gate_enabled | ai | bool | false | school | `13_KNOWLEDGE_BASE.md` §5/§7 |
| content.template_rotation_window | content | int | 5 (кандидат) | school | `14_CONTENT_PIPELINE.md` §2/§9 |
| content.default_video_provider | content | string | — (реализация) | school | `14_CONTENT_PIPELINE.md` §4/§9 |
| content.default_tts_provider | content | string | — (реализация) | school | `14_CONTENT_PIPELINE.md` §4/§9 |
| content.production_priority_scope | content | enum(platform_first/fifo) | platform_first (кандидат) | school | `14_CONTENT_PIPELINE.md` §6/§9 |
| realtime_tutor.require_biometric_consent_for_avatar | ai | bool | true | school | `15_REALTIME_TUTOR.md` §7/§9 |
| realtime_tutor.default_variant | ai | enum(hybrid/avatar_stream/library_assist) | library_assist (кандидат, R-06 §5) | school | `15_REALTIME_TUTOR.md` §3/§9 |

Примечание канона: «Категория `content` — новая (не входила в перечень §3.12 на момент P4); регистрация новой категории — часть этого append'а, не редизайн §3.12.» (`Database_Schema (Edufy).md:2836-2837`)

### §9.5 Новые enum'ы (дословная таблица, `Database_Schema (Edufy).md:2841-2848`):

| Enum | Значения | Источник |
|:--|:--|:--|
| KbSourceType | soviet_textbook, modern_textbook, extracted_methodology, hybrid | `13_KNOWLEDGE_BASE.md` §1.1 |
| KbLegalStatus | unreviewed, legal_review_pending, approved, rejected | `13_KNOWLEDGE_BASE.md` §1.1 |
| KbEntryStatus | draft, pending_moderation, published, archived | `13_KNOWLEDGE_BASE.md` §1.3 |
| ContentModuleStatus | decomposed, scripted, storyboarded, generating, consistency_checked, assembled, qa_pending, published, rejected, archived | `14_CONTENT_PIPELINE.md` §1.4/§3 |
| QaReviewVerdict | approved, rejected, needs_rework | `14_CONTENT_PIPELINE.md` §1.10/§3 |
| RealtimeMediaMode | hybrid, avatar_stream, library_assist, audio_only | `15_REALTIME_TUTOR.md` §3.1 |

Сверка со схемой: `ContentModuleStatus` (10 значений) 1:1 совпадает с `cnt_modules.status str(25)=decomposed (...)` из §A. `QaReviewVerdict` 1:1 совпадает с `cnt_qa_reviews.verdict str(15) (approved/rejected/needs_rework)`. Расхождений не найдено.

---

## §G. Внешние зависимости пайплайна

### Provider-абстракция (дословно, `Content_Engine.md:624-634` = `14_CONTENT_PIPELINE.md:255-266`):

> «`vid_generation_jobs.provider_adapter` — строковый идентификатор ВНУТРЕННЕГО адаптера (интерфейс уровня кода: `VideoGenAdapter`/`TtsAdapter`), не имя вендора, зашитое в структуру схемы. R-07 §A.1/A.3 фиксирует несколько взаимозаменяемых провайдеров (Kling/Runway/Veo для видео; ElevenLabs/Yandex SpeechKit/Cartesia для TTS) — таблица нейтральна: смена вендора = новое значение `provider_adapter` + конфиг адаптера (реализация), НЕ миграция схемы.»

### R-06 — конкретные провайдеры (real-time слой):

- **Streaming avatar**: Tavus Phoenix-4 (единственный явно real-time-архитектурный, sub-300ms заявлено вендором, RU в наборе 30+ языков), HeyGen Avatar Realtime ($0.05/сек = $3/мин потокового; «полный» разговорный тир ≈$0.20/мин), D-ID/Synthesia (partner-only RT, $0.05–0.15/мин) (`R-06_realtime-video.md:29-64`, таблица `189-202`).
- **Generative video (batch, НЕ real-time)**: Veo 3.1 (промпты EN-only официально, речь RU «не production-grade», $0.10–0.75/сек), Kling 3.0 (RU нет в официальном списке lip-sync языков), Runway Gen-4/4.5 ($0.05/сек Turbo), Pika/Luma (`R-06_realtime-video.md:66-101`).
- **Real-time TTS RU**: Cartesia Sonic/Sonic-Turbo (TTFB ≈200–250мс независимо, лучший TTFB-кандидат для RU), ElevenLabs Flash/Multilingual (TTFB 250мс/700–1200мс), Yandex SpeechKit (латентность документирована маркетингово, точных мс нет — `[UNVERIFIED]`, но «регуляторно чист для РФ») (`R-06_realtime-video.md:103-135`).

**Вердикт R-06** (дословно, `R-06_realtime-video.md:270-281`):

> «**GO-с-деградацией.** Real-time видео-tutor в брифинговом смысле (5.1–5.3) осуществим на горизонте 2026, но НЕ как «полная генерация нового видеоряда под каждую реплику» — это направление помечается **NO-GO-на-2026** для production... Рекомендация для P7.6 (не решение — предложение): **Вариант B как дефолт-путь**... с **Вариантом C как upgrade-path**...»

Три архитектурных варианта (A — streaming avatar only; B — pre-rendered library + live TTS, дефолт; C — гибрид avatar+library) и лестница деградации `hybrid → avatar_stream → library_assist → audio_only` — детали см. `Content_Engine.md` раздел «Real-time tutor» §3.

### R-07 — себестоимость batch-пайплайна (дословные числа, курс «76,13 ₽/$1 (ЦБ РФ на 08.07.2026)», `R-07_video-pipeline-costs.md:11-12`):

**A.1 baseline $/сек генерации:** Kling 3.0 — 0.10; Kling 2.6 Pro (audio off) — 0.049; Runway Gen-4.5 — 0.15; Veo 3.1 Fast/Lite — 0.15; Veo 3.1 Standard/Quality — 0.75 (таблица `R-07_video-pipeline-costs.md:18-26`).

**A.2 полная себестоимость минуты (пайплайн, не сырая генерация):**

> «Lean (макс. автоматизация, минимум human-QA) | 80–150 $/мин | 6 090–11 420 ₽/мин»
> «Standard (коммерческая студия, human-QA, blended models) | 150–400 $/мин | 11 420–30 452 ₽/мин»
> «Enterprise/hero-контент | 400–800 $/мин | 30 452–60 904 ₽/мин» (`R-07_video-pipeline-costs.md:44-48`)

> «**Рекомендуемый рабочий диапазон для P7.5/P7.7: Standard, 150–400$/мин (11 400–30 400 ₽/мин)**» (`R-07_video-pipeline-costs.md:55-58`)

**A.3 character-lock стоимость:** «≈5 генераций на локовку, $9.78–50 на персонажа... — ≈745–3 807 ₽, разовая, амортизируется через `style_profile`» (`R-07_video-pipeline-costs.md:70-73`).

**A.4 амортизация на просмотр** (таблица `R-07_video-pipeline-costs.md:94-97`): школьный/локальный override (50–200 просмотров/год) — 570–6 080 ₽/просмотр (10 мин) / 1 026–10 944 ₽/просмотр (18 мин); дефолтный/региональный/национальный (5 000–50 000 просмотров/год) — 2.3–61 ₽/просмотр (10 мин) / 4.1–109 ₽/просмотр (18 мин).

> «**Ключевая находка**: batch-видео экономически жизнеспособно только при широком переиспользовании через scope-наследование `kb_`... не довод против school-level override как механики..., а довод за приоритизацию дефолт-уровня контента в пайплайне P7.5» (`R-07_video-pipeline-costs.md:99-108`)

### Data-residency / трансграничная передача (R-08 L10, дословно):

> «L10 | Third-party AI-провайдеры (видео-gen/TTS) обрабатывают ПДн/биометрию детей за пределами РФ | P1 | 152-ФЗ (локализация хранения данных РФ, CONCEPT §8 п.4) | **Provider-абстракция P7.5/P7.6 обязана включать data-residency constraint как критерий выбора вендора** (RU-хостинг или контрактная гарантия обработки в РФ), договор-поручение обработки (DPA) с каждым внешним AI-провайдером | решаемо дизайном (критерий в provider-абстракции)» (`R-08_content-legal.md:161`)

**Проверка отражения в дизайне:** раздел «Provider-абстракция» `Content_Engine.md §4` (цитата выше, `Content_Engine.md:624-634`) **не содержит ни слова про data-residency** ни как критерий выбора адаптера, ни как поле схемы — см. §I W11-8.

---

## §H. Правовой режим AI-контента (R-08 §b)

Дословные тезисы (`R-08_content-legal.md:68-93`) с пометкой источника:

1. **«Автором по ГК РФ (ст. 1228, 1257, 1259) может быть только человек — ИИ не обладает правосубъектностью и не признаётся автором ни доктриной, ни судами»** — **подтверждено** ссылкой на нормы ГК РФ (ст. 1228, 1257, 1259) внутри документа.

2. **«Контент, созданный полностью автоматически без документируемого творческого вклада человека, формально не охраняется авторским правом как объект — риск для платформы: третьи лица могут копировать неохраняемый AI-контент»** — вывод из тезиса 1, без отдельной статьи-нормы (следствие, не прямая цитата закона).

3. **«Практический критерий охраноспособности — документируемый творческий вклад: выбор промптов, отбор/комбинирование результатов, редактирование, финальная компоновка (суды признавали исключительные права при доказанном человеческом творческом процессе — практика по делам А56-52652/2024, А60-9929/2025, А42-3966/2023)»** — **подтверждено ссылкой на судебную практику**, НО в конце документа явно помечено: «даты/номера дел из синтеза perplexity, не проверены по первоисточнику (КАД арбитр) — `[UNVERIFIED номера дел]`, флаг для юриста» (`R-08_content-legal.md:216-218`). Т.е. подтверждение источником есть, но сам источник документ прямо маркирует как неверифицированный.

4. **«Ответственность платформы: независимо от статуса авторства, владелец сервиса отвечает за допустимость публикуемого контента (аналог хостинг-провайдера/организатора распространения информации)... ссылка «это сгенерировал ИИ» ответственности не снимает (устойчивый вывод судебной практики 2024–2025)»** — обоснование по аналогии + отсылка на «устойчивый вывод судебной практики», без конкретных номеров дел для ЭТОГО тезиса (в отличие от тезиса 3).

5. **«Проект закона «Об основах гос. регулирования ИИ» (Минцифры, март 2026, вступление 2027+, `[UNVERIFIED дата вступления]`): вводит обязательную маркировку AI-контента + штрафы... presumption виновности оператора при вреде от AI-результата»** — источник документа сам маркирует как **`[UNVERIFIED]`** (не принятый закон, законопроект). Штрафные ставки также помечены `[UNVERIFIED]` до принятия финальной редакции.

6. **«Для платформы это означает: закладывать маркировку AI-фрагментов + журнал генераций (prompt-лог, версия модели, источники) архитектурно уже сейчас, не постфактум»** — это рекомендация research-документа, НЕ норма закона (закон ещё не принят per тезис 5) — практическая превентивная мера, не юридическое требование de lege lata.

**Вывод по §H:** тезисы 1 и 3 (частично) подтверждены прямыми ссылками на ГК РФ и практику; тезис 5 (маркировка AI-контента, ключевой драйвер требования полей в §C) **сам документ помечает как неподтверждённый принятой нормой** — законопроект, не действующий закон, с explicit `[UNVERIFIED]`.

---

## §I. Расхождения канона

**W11-1. Метка волны в шапке §9 не совпадает с фактическим содержанием (Known Deviation, самим каноном признано).**
(а) Заголовок: «## 9. Волна W9: контент-движок» (`Database_Schema (Edufy).md:2759`).
(б) Тело того же раздела: «фактические порядковые номера в топологии §6 — **W10** (kb_) и **W11** (cnt_/vid_)... обнаружено при исполнении, зафиксировано как Known Deviation» (`Database_Schema (Edufy).md:2767-2773`).
(в) Не блокирует, т.к. сам канон предупреждает читателя явно (`§9.9 п.4`), но при беглом grep по «W9» можно ошибочно решить, что это тот же W9, что и read-models P4.1 (`jrn_parent_digest`) — реальная W9 уже занята другой волной.

**W11-2. Обещанная доработка FK `kb_pretraining_completions.video_ref → vid_assets` отсутствует в реестре additive-колонок консолидации.**
(а) `Content_Engine.md:275-278` (домен `kb_`, таблица `kb_pretraining_completions`): «`video_ref uuid? (форвард-ссылка на будущую `vid_` сущность — БЕЗ FK сейчас, т.к. `vid_` не существует до «Пайплайн контента»; **тот раздел при создании домена добавляет реальный FK этой колонки**, паттерн `bil_payments.external_id`)».
(б) Раздел «Пайплайн контента» (`Content_Engine.md` §9, schema-delta) **не содержит** такой записи — ни в таблице новых таблиц (`Content_Engine.md:729-742`), ни в additive-колонках (там перечислены только real-time-tutor колонки, `Content_Engine.md:1105-1109`). Консолидированный §9.2 в `Database_Schema (Edufy).md:2807-2814` тоже не содержит этой строки.
(в) Блокирует: реализатор P12, ищущий полный FK на `vid_assets` от `kb_pretraining_completions`, не найдёт задокументированного решения — остаётся отложенная ссылка без FK навсегда, вопреки явному обещанию в §5 «Базы знаний».

**W11-3. Roadmap утверждает, что «обязательные поля возрастной категории/знака + AI-маркировки» уже в дизайне P7.5, но фактического DDL этих полей НЕТ ни в одной таблице `cnt_`/`vid_`.**
(а) `01_IMPL_ROADMAP.md:164`: «G5 — возрастная классификация видео... публикация любой единицы `vid_`/`cnt_` без возрастной категории + знака информационной продукции (**обязательные поля — уже в дизайне P7.5**)»; `01_IMPL_ROADMAP.md:165`: «G6... флаг «AI-generated» + маркировка в плеере + журнал генераций закладываются в W11 сразу»; `01_IMPL_ROADMAP.md:133,210` — то же утверждение продублировано.
(б) §A этого отчёта (полная выписка DDL `cnt_courses`, `cnt_modules`, `vid_assets`, `cnt_qa_reviews` из `Content_Engine.md`/`14_CONTENT_PIPELINE.md`) — таких полей нет физически.
(в) Блокирует напрямую: это самое серьёзное расхождение отчёта — Ф3-гейты G5/G6 (`01_IMPL_ROADMAP.md`) не могут быть закрыты, т.к. носитель данных для «100% published: возрастная категория, AI-маркировка» не спроектирован. P12 обязана либо спроектировать эти поля заново (не консолидация, а новый дизайн), либо явно эскалировать несоответствие roadmap↔схема.

**W11-4. R-08 L10 (data-residency-критерий для provider-абстракции) не отражён в разделе Provider-абстракция дизайна.**
(а) `R-08_content-legal.md:161` (риск L10): «Provider-абстракция P7.5/P7.6 обязана включать data-residency constraint как критерий выбора вендора (RU-хостинг или контрактная гарантия обработки в РФ), договор-поручение обработки (DPA) с каждым внешним AI-провайдером».
(б) `Content_Engine.md §4` (`Content_Engine.md:624-634`) описывает `provider_adapter` только как «строковый идентификатор ВНУТРЕННЕГО адаптера»/нейтральность к вендору — ни слова о data-residency-критерии выбора или DPA.
(в) Усложняет: реализация может выбрать провайдера (напр. Veo/Kling — оба не РФ) без архитектурного гейта на data-residency, т.к. дизайн-документ не проектирует этот критерий как часть контракта адаптера.

**W11-5. `Legal_Compliance.md` не содержит ни 436-ФЗ, ни маркировку AI-контента, ни возрастную классификацию — вопреки тому, что R-08 и roadmap считают эти нормы применимыми к контент-движку.**
(а) `R-08_content-legal.md` §d (436-ФЗ), §b (AI-маркировка) — детальный разбор с реестром рисков L5/L8.
(б) `docs/03_Dev/Legal_Compliance.md` — grep по «436», «возрастн», «маркиров», «AI-контент», «информационн» даёт единственное совпадение: строка про COPPA (US-рынок, нерелевантно РФ) — `Legal_Compliance.md:38`. Раздела про 436-ФЗ, возрастную маркировку или AI-контент нет вообще (проверено по оглавлению `## 1`–`## 12`, ни один заголовок не касается content-специфики).
(в) Усложняет: единый юридический реестр проекта (`Legal_Compliance.md`) не синхронизирован с P7-контент-движком — при аудите комплаенса контент-волна выпадает из общей картины, если аудитор не знает про `R-08_content-legal.md` отдельно.

**W11-6. Опечатка в `14_CONTENT_PIPELINE.md` (не устранена в первоисточнике) устранена в консолидированной копии без пометки правки.**
(а) `14_CONTENT_PIPELINE.md:158` (`vid_generation_jobs`): «`status str(15)=queued (...) · attempt smallint=1 · · ai_task_id → ai_tasks ·`» — двойная точка-разделитель (артефакт копипаста).
(б) `Content_Engine.md:532` — тот же фрагмент: «`attempt smallint=1 · ai_task_id → ai_tasks ·`» — одинарная точка, опечатка исправлена молча (без пометки как правка консолидации).
(в) Минорно, не блокирует; отмечено для полноты — при сверке «дословно ли перенесено» это единственное текстовое расхождение двух копий одной DDL-таблицы.

**W11-7. `content.production_priority_scope` — принудительность правила не решена дизайном, но инвариант 65/66 формулируются как обязательные («NOT NULL», «guard») без учёта этой мягкости.**
(а) `Content_Engine.md:773-776` (открытый вопрос №4 пайплайна): «`content.production_priority_scope` — жёсткость приоритета (мягкая очередь vs полная блокировка school-курсов до исчерпания дефолт-уровня) — продуктовый вопрос, не архитектурный».
(б) Инварианты §E (63–67) не упоминают приоритизацию вообще — она не инвариант, а `set_`-настройка (§F). Формального противоречия нет, но граница между «инвариант» (жёсткое правило) и «мягкая приоритизация» (`content.production_priority_scope`) не проведена явно в едином месте — легко перепутать при реализации очереди продакшна.
(в) Низкая опасность, отмечено для полноты картины границ P12.

Итого: **7 пронумерованных расхождений**, из них W11-3 и W11-4/W11-5 — регуляторный кластер высокой опасности (см. финальную сводку), W11-2 — архитектурный пробел средней опасности, W11-1/W11-6/W11-7 — низкая опасность (самоописанные/косметические).

---

## §J. Отрицательные результаты

1. **Искал поле/таблицу retention для `vid_assets`** (запрос: grep `retention\|expires_at\|TTL` в `Content_Engine.md` секции «Пайплайн контента») — **не найдено**. В отличие от `att_files.expires_at` (упомянуто как паттерн tombstone в конвенциях §0, `Database_Schema (Edufy).md:85-87`), у `vid_assets` нет `expires_at`/retention-поля — сроки хранения сгенерированного видео канон не называет.

2. **Искал DEFERRABLE/двухфазный-констрейнт синтаксис для циклической FK** (запрос: grep `DEFERRABLE\|deferred\|двухфазн` в `Database_Schema (Edufy).md` §9 и `Content_Engine.md`) — упоминается только словосочетание «двухфазная запись» как один из НЕвыбранных вариантов реализации (`Content_Engine.md:778`: «техника реализации (nullable + отложенное заполнение vs junction-таблица) — не решается на уровне дизайна»); ни PostgreSQL `DEFERRABLE INITIALLY DEFERRED`, ни конкретный механизм не названы нигде.

3. **Искал владельца `cnt_*`/`vid_*` в карте модулей** (запрос: grep `ContentStudio` в `19_MODULE_MAP.md`) — **найдено**: `ContentStudio` владеет `kb_*`, `cnt_*`, `vid_*` (M12), зависит от `Platform, Library, AiCore, Files` (`19_MODULE_MAP.md:61`). Не отрицательный результат, но фиксирую для полноты — единственная строка, отвечающая на этот вопрос.

4. **Искал поле «журнал генераций» (prompt-лог, версия модели) как таблицу/колонку схемы** (запрос: grep `prompt.?лог\|журнал генераций\|model_version\|prompt_log` в `Content_Engine.md`/`14_CONTENT_PIPELINE.md`) — **не найдено**. Требование сформулировано только в `R-08_content-legal.md` (риск L4: «Журнал генераций (prompt-лог, версия модели, редакторские правки, финальная компоновка человеком) как доказательство творческого вклада») и продублировано в `01_IMPL_ROADMAP.md` как обещание («журнал генераций закладываются в W11 сразу»), но носителя данных в DDL нет — см. также W11-3.

5. **Искал явное поле `school_id` на `cnt_courses`/`cnt_modules`** (запрос: чтение DDL §A) — **не найдено**, и это НЕ дефект: архитектурное решение явно обосновано — scope наследуется через `cnt_courses.kb_entry_id → kb_entries` (которая уже несёт полиморфный `scope`), денормализация `school_id` не нужна (`Content_Engine.md:462-470`).

6. **Искал упоминание конкретного вендора object storage/CDN для `vid_assets.storage_ref`** (запрос: grep `S3\|CDN\|object storage` в `Content_Engine.md` секции контент-пайплайна) — **не найдено** предметно для `vid_`: поле `storage_ref str(500)` описано только как «ключ/URL объектного хранилища» (`Content_Engine.md:543`) по паттерну as-is `lsn_media`, без названия конкретного провайдера/CDN — вне scope дизайна (Scope Excluded явно: «реальный выбор вендора видео-ген/TTS (config уровня реализации)», `Content_Engine.md:417-418`, распространяется по аналогии и на storage).

7. **Искал точный порог перехода LoRA vs character sheets** (запрос: чтение `Content_Engine.md §7`) — **не найдено количественно**: «R-07 §A.3 не даёт точного порога переиспользования» — открытый вопрос №3 пайплайна (`Content_Engine.md:770-772`), решается конфигом адаптера на реализации.

8. **Искал holder-механизм платформенного биллинг-аккаунта для batch-производства** (запрос: grep `holder_type` в `Database_Schema (Edufy).md` §9.9 и `12_MONETIZATION.md`) — частично найдено как НЕ решённый пункт: «Механизм `bil_credit_accounts.holder_type`-расширения под платформенного держателя batch-производства (P7.7 §6.1) — не решён, реализация» (`Database_Schema (Edufy).md:2952-2953`); подтверждено в `12_MONETIZATION.md:894` («механизм `holder_type`-расширения не решён (реализация)»).

---

## Сводка (для планировщика)

- **10 таблиц** `cnt_`/`vid_` выписаны дословно с полным составом колонок/FK/unique/индексов (§A); DDL реально живёт в `Content_Engine.md`/`14_CONTENT_PIPELINE.md`, НЕ в `Database_Schema (Edufy).md` §9.1 (та секция — только реестр зависимостей).
- **7 расхождений** найдено: W11-1 (метка волны W9 vs W10/W11, самоописанная), W11-2 (обещанный FK `kb_pretraining_completions.video_ref` не доведён до консолидации), W11-3 (regulatory-поля возрастной категории/AI-маркировки — roadmap утверждает «уже в дизайне», по факту отсутствуют в DDL), W11-4 (data-residency-критерий R-08 L10 не отражён в provider-абстракции), W11-5 (`Legal_Compliance.md` не содержит 436-ФЗ/AI-маркировку вовсе), W11-6 (опечатка, косметика), W11-7 (граница инвариант/мягкая настройка для priority_scope).
- **3 самых опасных одной строкой:**
  1. W11-3 — Ф3-гейты G5/G6 требуют полей возрастной категории и AI-маркировки «уже в дизайне», а в DDL их нет — P12 не сможет закрыть эти гейты без нового дизайн-решения.
  2. W11-4 — критерий data-residency для выбора видео/TTS-провайдера (юридически обязателен по R-08 L10) не встроен в provider-абстракцию — реализация может выбрать не-РФ вендора без архитектурного барьера.
  3. W11-2 — циклическая FK-подобная связка `kb_pretraining_completions.video_ref → vid_assets`, обещанная дизайном базы знаний, не появляется в реестре additive-колонок волны W11 — форвард-ссылка рискует остаться недоделанной навсегда.
- Файл создан: `/home/vostrikov/projects/edufy/plans/2026.08.06-EDUFY-BUILD/findings/P12-canon-w11-content-recon.md` (единственный новый файл).
