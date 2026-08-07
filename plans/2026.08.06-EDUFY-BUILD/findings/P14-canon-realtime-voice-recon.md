# P14 — разведка канона: интерактивный контур, голос, real-time медиа, биометрия (READ-ONLY)

> Слой 1 (`plan-protocol` §16). Дата: 2026-08-07. Режим: READ-ONLY чтение канона Edufy v2
> (`docs/03_Dev/**`, `plans/EDUFY-2/**`) и **репозитория смежного пакета Loqum**
> (`~/projects/packages/loqum`, чужой репо — только чтение). Ни один файл не изменён.
> Назначение: дать фазе P14 дословные нормативные тексты, фактическое состояние внешней
> зависимости и перечень расхождений, чтобы items не пересказывали канон по памяти.

---

## §A. Носители интерактивного контура — as-is DDL (`Database_Schema (Edufy).md` §1)

Все таблицы ниже описаны каноном как **as-is** (июньский MVP). Greenfield-сброс (D1/D19)
удалил их код и миграции; **ни одна фаза плана их не создаёт** (D93 — см. §C.1). То есть на
входе P14 это спецификация без реализации.

### A.1 `ai_sessions` (миграция `2026_06_17_000460`)

| Поле | Тип | Примечание разведки |
|:--|:--|:--|
| `id` | uuid PK | — |
| `lesson_id` | uuid?, index → `lsn_lessons` nullOnDelete | **цель не существует** (волна `lsn_` без адресата) |
| `student_id` | uuid, index → `users` cascadeOnDelete | — |
| `school_id` | uuid?, index → `org_schools` nullOnDelete | tenancy-скоуп |
| `class_id` | uuid?, index → `org_classes` nullOnDelete | — |
| `discipline_id` | uuid, index → `edu_disciplines` cascadeOnDelete | `edu_disciplines` — минимальная редакция D34 (P2) |
| `methodology_id` | uuid?, index → `edu_methodologies` nullOnDelete | **цель не существует** (волна `edu_` без адресата) |
| `current_textbook_page` | integer? | — |
| `textbook_id` | uuid?, index → `lib_textbooks` nullOnDelete | **цель не существует** (волна `lib_` без адресата) |
| `started_at` | ts useCurrent · `ended_at` ts? · `duration_sec` int? | — |
| `attention_avg` | decimal? | поведенческая метрика ребёнка (person-level) |
| `tasks_total` · `tasks_completed` · `hint_requests` · `self_corrections` | smallint default 0 | — |
| `llm_model` str(100)? · `vlm_model` str(100)? · `stt_provider` str(50)? | — | метеринг-поля уровня сессии |
| `status` | string(20) default `active` | машины состояний канон не описывает |
| `created_at`/`updated_at` | ts | — |

**Additive-дельты, объявленные каноном волной W10/W11 (§9.2 «Additive-колонки»):**

| Таблица | Колонка/значение | Помета канона | Источник |
|:--|:--|:--|:--|
| `ai_sessions` | `kb_topic_id uuid? → kb_topics` | `(P7 D-5)` | `13_KNOWLEDGE_BASE.md` §7 |
| `ai_sessions` | `realtime_media_mode str(20)? (hybrid/avatar_stream/library_assist/audio_only)` | `(P7 D-16)` | `15_REALTIME_TUTOR.md` §9 |
| `ai_agents` | новое `code`-значение `tutor_realtime_media` | `(P7 D-17)` | `15_REALTIME_TUTOR.md` §9 |
| `idt_consents` | новое допустимое значение `type = ai_video_biometric` (domain-словарь, не DDL) | `(P7 D-18)` | `15_REALTIME_TUTOR.md` §9 |

Новые ключи `set_`, объявленные каноном (кандидаты, §9 док 15):
`realtime_tutor.require_biometric_consent_for_avatar` (category `ai`, bool, дефолт **`true`**,
`scope_levels=[school]`) `(P7 D-19)` · `realtime_tutor.default_variant`
(category `ai`, enum `hybrid|avatar_stream|library_assist`, дефолт-кандидат **`library_assist`**,
`scope_levels=[school]`) `(P7 D-20)`.

### A.2 `ai_vlm_results` (миграция `2026_06_17_000490`)

`id uuid PK · ai_session_id uuid index → ai_sessions cascadeOnDelete · triggered_at ts useCurrent ·
trigger_type str(30) · image_hash str(64)? («Хранится только хэш скриншота, не само изображение» —
дословно) · recognized_text text? · current_step text? · progress_percent smallint? · errors jsonb? ·
hint_type str(20)? · pedagogy_tag str(50)? · vlm_confidence decimal? · vlm_latency_ms int? ·
raw_response jsonb? · created_at ts?`

### A.3 Соседи, которые каноном отнесены к тому же контуру, но зависят от несуществующих волн

`lsn_lessons` (FK на `edu_materials`/`edu_methodologies`/`crs_courses`/`crs_steps`/`tut_students`/
`lib_pages` — **шесть несуществующих целей**), `lsn_tasks`, `lsn_media`, `lsn_screenshots`
(`lesson_id` + `ai_session_id` + `vlm_result_id` + `textbook_page_id`), `lsn_assignments`,
`lsn_events`. Все они — периметр волны `lsn_`, **у которой в плане нет адресата** (назначает
P0.15, `handoff.md` блок Remaining).

### A.4 `idt_consents` (as-is, носитель согласий)

`id · parent_id → users · student_id → users · type str(50) · policy_version str(20) · granted bool ·
granted_at ts(6) useCurrent · revoked_at ts(6)? · ip · user_agent · evidence_hash str(64)? ·
seq bigint GENERATED ALWAYS AS IDENTITY`; **append-only по конструкции** (отзыв = новая строка),
индекс `(student_id, type, granted_at, seq)`. Платформенные типы (`school_id = NULL`):
`pd_processing`, `voice_processing`, `camera_*`, `marketing`; school-scoped:
`messaging`, `social_participation`, `media_publication`, `ai_behavior_analysis`,
`ai_parent_summary`; добавлено волной WD-5: `marketplace_live_participation`.
Реализация контура — **P2.6** (`ConsentService`, append-only, «последнее согласие побеждает»).

---

## §B. Инварианты фазы — дословно (`Database_Schema (Edufy).md` §9.6)

**Инв. 60 (педмодель уровня 2, волна W10):**
> «Сократ-инвариант уровня 2 (платформенный, аналог D13/`jrn_marks`): агент `tutor` в режиме
> уровня 2 не формулирует готовое пошаговое решение — только наводящие вопросы
> (enforcement-адресат — `11_EVAL_SAFETY.md`, здесь декларация).»

**Инварианты 68–73 (real-time видео-tutor, `15_REALTIME_TUTOR.md` §8 a–f):**

| № | Тело дословно (сжатие только пробелов) |
|:--|:--|
| 68 | «Аудио-приоритет деградации: порядок деградации всегда сохраняет голосовую непрерывность первой — визуальный слой деградирует ДО того, как деградирует аудио, никогда наоборот.» |
| 69 | «Единство биллинга: real-time медиа-сессия без `ai_tasks`-записи (`agent_code=tutor_realtime_media`) не существует как оплаченный compute-расход (сессионная гранулярность, аналог инв. 63).» |
| 70 | «Сократ-инвариант наследуется без изменений: видео не меняет инв. 60 — агент `tutor` в real-time-режиме так же не выдаёт готовое решение по шагам; видео — форма подачи, не смена педагогической философии.» |
| 71 | «Лестница деградации не пропускает ступени: переход `media_mode` возможен только на соседнюю ступень (`15_REALTIME_TUTOR.md` §3.2) — аналог инв. 66.» |
| 72 | «Биометрическое согласие — потолок на старте: сессия не стартует выше `library_assist`, если `idt_consents(consent_type=ai_video_biometric)` не подтверждено для ученика — независимо от тира/сети (согласие — юридический гейт, проверяется ДО сетевой/стоимостной логики).» |
| 73 | «Полный live-generative-video не реализуется: буквальное прочтение „новый видеоряд под каждую реплику“ — вне архитектуры контура (R-06 NO-GO-на-2026); попытка обойти через кастомную генерацию — нарушение вердикта, эскалация, не тихая реализация.» |

**Отрицательный результат разведки (важен для DoR):** enforcement-реестр инвариантов
(`docs/03_Dev/Database_Schema (Edufy).md`, вход P0.11) покрывает номера **74–102**. Для номеров
**60 и 68–73 механизм проверки не назван нигде** — ни точки enforcement, ни детектор-запроса;
у инв. 60 адресатом назван документ (`11_EVAL_SAFETY.md`), а не носитель или тест. Это тот же
класс, что F-77 и что уже зафиксировано по 39–48/77/78 (P8.7), денежным (P9.7), коммуникационным
(P10.8), kb- (P11.6) и контентным (P12.6) номерам.

---

## §C. Real-time контур: режимы, лестница, биллинг (`15_REALTIME_TUTOR.md`)

### C.1 Четыре режима (§3.1 дословно, вариант R-06 в скобках)

| `media_mode` | R-06 | Видеослой | Latency | Стоимость |
|:--|:--|:--|:--|:--|
| `hybrid` | C | streaming avatar + library-инъекции | 300–800 мс аватар | самый дорогой |
| `avatar_stream` | A | streaming avatar (Tavus/HeyGen-класс) | 300–800 мс | avatar + TTS |
| `library_assist` | **B (дефолт, R-06 §5)** | подбор готового сегмента `vid_assets` + live TTS поверх | ~0 доп. задержки | только TTS-минуты |
| `audio_only` | ниже B | нет видео, TTS/статичное изображение | голос в бюджете | дешевле всех |

### C.2 Лестница деградации (§3.2)

Соседние переходы обоих направлений:
`hybrid ↔ avatar_stream ↔ library_assist ↔ audio_only`. Прыжок `hybrid → audio_only` напрямую
запрещён (инв. 71). Апгрейд обратно возможен на любом восстановлении условия — «деградация не
односторонняя», «не залипает на дне» (дословно). Три независимых триггера **в порядке
приоритета**: (1) сеть — битрейт → frame rate → буфер → статичное изображение/audio-only
(R-06 §1e); (2) согласие — **потолок на старте**, не деградация в процессе; (3) стоимость/тир —
деградация до `library_assist` при исчерпании грант-лимита посреди сессии.

### C.3 Latency budget (§4)

Голос ребёнка → первый байт TTS: **бюджет 300–500 мс, предел 800 мс**, не зависит от `media_mode`.
Видео при активном диалоге: 500 мс–1.5 с, предел 3 с, «держится только если аудио стабильно».
Library-выбор: ~0 доп. задержки («подбор готового `vid_assets`, не генерация»).
Полная генерация видеоряда на лету: «НЕДОСТИЖИМО».

### C.4 Биллинг сессии (§6 дословно)

> «Гранулярность списания — на закрытие сессии, не на каждый turn … Loqum `session.close`-событие →
> Edufy создаёт ОДНУ `ai_tasks`-запись на сессию с агрегированной стоимостью … а не по записи на
> каждую реплику диалога (которых в turn-taking-цикле может быть десятки — гранулярный per-turn
> биллинг создал бы избыточный объём строк без продуктовой пользы)».

Автономия контура — `auto` (репетиторство M7), «видео не меняет автономию контура, только его
стоимость/визуал». `ai_sessions.kb_topic_id` действует без изменений: «Видео не вводит второй
источник знаний».

### C.5 Правовой стык §7 — **тезис канона, вынесенный на внешнюю проверку**

Канон объясняет, почему биометрия нужна именно для avatar/hybrid:
> «live-синхронизация мимики/губ аватара с живым голосом ребёнка (turn-taking) технически требует
> анализа голосовых характеристик в реальном времени (даже если это делает внешний провайдер
> Tavus/HeyGen, не Edufy) — это идентифицирующая обработка биометрических данных per R-08 §c.»

Первоисточник (`20_research/R-08_content-legal.md` §c) формулирует **у́же**: биометрия — при
«устойчивой привязке к профилю ученика/распознавании», а `ai_video_biometric` рекомендован
«**если** контур P7.6 будет использовать voice/face для аутентификации, **а не только для
диалога**». То есть §7 дока 15 расширил первоисточник за его собственную границу — см. §E WI-5 и
внешнюю сверку `findings/P14-external-biometric-voice-legal-rag.md` §2.

### C.6 Открытые вопросы самого канона (§«Открытые вопросы» дока 15)

1. Запрос-кандидат **#7** — видео-трек внутри LiveKit-комнаты Loqum vs отдельный WebRTC-канал к
   avatar-провайдеру — «не решается здесь, адресат LOQUM-план».
2. Объём библиотеки Варианта B для «длинного хвоста» вопросов — эмпирический вопрос пилота.
3. Yandex SpeechKit — TTFB не публичен, «требует собственного бенчмарка».
4. Enterprise-ценообразование streaming avatar — непрозрачно, «требует переговоров».
5. Расширение event-протокола под медиа-события (#9) — низкий приоритет, не блокер.
6. **Точная граница «биометрии» для голосового turn-taking без видео** — «остаётся к внешнему
   юристу (R-08)».

---

## §D. Голосовой контур (`09_VOICE_LOOP.md`) и граница Loqum↔Edufy

### D.1 Два сценария

**Репетиторство (M7, as-is):** `POST /v1/sessions` с `host.context` под схему `edufy.lesson@N`
(`lesson_id`/`student_id`/`book_id`/`page_id`), двусторонний диалог с барж-ином, интерактивные
команды `edufy.draw_arrow@1`/`edufy.highlight_region@1`/`edufy.show_hint@1`. Автономия `auto`.

**Диктовка отчёта (M5):** однонаправленный STT-поток → `ai_tasks(agent_code=report_dictation,
external_session_id=Loqum.session_id, subject=NULL, confirm_required=true, status=queued)` →
агент-структуризатор даёт `{route_to, structured_draft}` → `awaiting_confirmation` → учитель
правит и подтверждает **и intent, и текст** → `confirmed` → INSERT в целевую таблицу
`route_to ∈ {tch_reports, jrn_behavior_notes, soc_posts}` с `ai_task_id` → `completed` → списание.
Автономия `confirm`, two-phase.

### D.2 Граница ответственности (§3 дословно)

| Ответственность | Кто |
|:--|:--|
| Голосовой транспорт, turn-taking, event-протокол, `host.context` | **Loqum** |
| STT-транскрибация (провайдер) | Loqum |
| Определение `route_to` + структурирование драфта | **Edufy** (агент `report_dictation`) |
| Two-phase confirm, запись в целевую таблицу, аудит, кредиты | **Edufy** |
| Интерактивные команды репетитора | Loqum-контракт; Edufy — только регистрация schema/payload |

«Loqum host-агностичен по дизайну (ADR-011) … Нарушение этой границы (попытка структурировать
внутри Loqum) — scope creep, зафиксированный запрет A-03 §4.5.»

### D.3 Шесть запросов Edufy к LOQUM-DEV (§4) и их **фактическая диспозиция на стороне Loqum**

Разведка репозитория `~/projects/packages/loqum/plans/LOQUM-DEV/handoff.md` (READ-ONLY,
дата документа 2026-07-12) даёт ответ, которого канон Edufy не знает:

| # | Запрос Edufy (канон) | Диспозиция Loqum (D13/D14 их плана) |
|:-:|:--|:--|
| 1 | Профиль «одностороннего STT-потока» (диктовка без TTS) | **принят** → `ADR-020` + `turn_policy`, item P2.1 |
| 2 | Реальные STT/LLM/TTS-провайдеры (Yandex/Sber) | **P2.8 🔑**, гейт P0.6 — ключи/квоты владельца Loqum |
| 3 | Запись/экспорт сессии (`/export`, `/timeline`, `/clips`) | **P3**, не начата |
| 4 | Registry публикации схем/команд | P2.5 frame + P3.3 |
| 5 | MCP-мост для диктовки | **ОТКЛОНЁН** — периметр Edufy, не Loqum |
| 6 | Публичный `@loqum/sdk` | P2.6 |
| 7–8 | Видео-трек/avatar (из дока 15 §5) | **`ADR-019` контрактная рамка, transport decision-pending** |

### D.4 Фактическое состояние Loqum на 2026-08-07 (repo-grounded)

Status Board `plans/LOQUM-DEV/plan.md`: **P0 4/7 🟡 · P1 4/9 🟡 · P2 0/10 ⬜ · P3 0/6 ⬜ · P4 0/5 ⬜**.
Последний коммит с кодом — `3c5b58f feat: P1.6 — echo-вертикаль` (2026-07-12); после него только
docs/chore (последний — 2026-07-31). Работает как **код**: Session API v2, event-протокол
(47 типов), turn detection (Silero VAD + smart-turn), echo-вертикаль. **Не работает:** реальные
провайдеры (P2.8 за внешним гейтом P0.6), запись/экспорт (P3), публичный SDK (P2.6),
видео/avatar (только контрактная рамка ADR-019).

**Вывод разведки:** формулировка D32 «Loqum не готов» на 2026-08-07 **подтверждается фактом**:
голосовой продукт (а не транспортный PoC) невозможен до закрытия чужого гейта P0.6, который
находится вне контроля программы Edufy.

---

## §E. Расхождения канона, обнаруженные разведкой (WI-1 … WI-11)

| # | Расхождение | Свидетельство | Класс |
|:--|:--|:--|:--|
| WI-1 | **Канон описывает контур `tutor` как живущий ВНЕ `ai_tasks`-lifecycle** («отдельный, ДО-фундаментальный AI-контур … не проходит через `ai_tasks`-lifecycle вовсе», `Agent_Design.md` §1/§2.7 и DP-06 §0), но **инв. 69 требует `ai_tasks`-запись на каждую медиа-сессию**, а D93 плана объявил единственный контур | `Agent_Design.md` §1 строка `tutor` («N/A — не проходит через `ai_tasks`-lifecycle»), §3 («вне `ai_tasks`-lifecycle — параллельный контур»); `Database_Schema` §9.6 инв. 69 | **прямое самопротиворечие канона** |
| WI-2 | Носители интерактива (`ai_sessions`, `ai_vlm_results`) описаны как as-is, но **не создаются ни одной фазой** (D93 явно: «`ai_sessions`/`ai_vlm_results`/`lsn_*` фазой не заводятся») — потребитель есть, производителя нет | `plan.md` §5 D93; `phases/P8.md` P8.1 п. 6 («`ai_session_id` не создаётся») | **дыра производитель↔потребитель** |
| WI-3 | Половина FK `ai_sessions` смотрит на **несуществующие волны** (`lsn_lessons`, `edu_methodologies`, `lib_textbooks`) — воспроизвести DDL дословно физически невозможно | §A.1 | ложная посылка as-is (класс F-66/D34/D41/D50) |
| WI-4 | **`vid_assets` не имеет ни одного адресуемого признака темы** (`module_id`, `scene_id`, `asset_type`, `storage_ref`, `duration_seconds`, `mime_type`, `generation_job_id`) — но док 15 §3.1 требует «подбор готового сегмента `vid_assets`» для `library_assist`; путь подбора каноном не описан нигде | `14_CONTENT_PIPELINE.md` §1.9; `15_REALTIME_TUTOR.md` §3.1 | **механизм отсутствует** |
| WI-5 | §7 дока 15 объявляет липсинк аватара «идентифицирующей обработкой биометрических данных», **расширяя первоисточник R-08 §c**, который квалифицирует биометрию только при «привязке к профилю/распознавании» и рекомендует тип согласия **условно** («если … для аутентификации, а не только для диалога») | §C.5 | **юр-тезис шире первоисточника** (внешняя проверка — `P14-external-…` §2) |
| WI-6 | Канон нигде не описывает **машину состояний `ai_sessions`**: колонка `status str(20) default active` есть, перечня значений и рёбер нет; при этом лестница деградации (инв. 71) — фактически вторая машина на той же строке | §A.1, §C.2 | пробел спецификации |
| WI-7 | «Это ИИ»-напоминание объявлено **платформенным hard-floor каждые 15 минут** (`Eval_Design.md` §2) со ссылкой на «California-закон начало 2026 — паттерн, не юрисдикционно-специфичный»; действующей нормы РФ, требующей раскрытия, канон не называет | `Eval_Design.md` §2 | обоснование внешним правом другой юрисдикции |
| WI-8 | Кризис-контур: `ai_crisis_events.ai_session_id` **есть в as-is DDL**, но P8.1 сознательно её не создаёт (носителя нет, D93); при появлении `ai_sessions` колонка обязана вернуться, иначе урочный источник кризиса нечем связать с сессией | §A.1 (as-is), `phases/P8.md` P8.1 п. 6 | отложенная ссылка без адресата |
| WI-9 | Уровень 1 педмодели (предобучение видео-курсом) имеет носитель и порт (`PretrainingGate`, P11.5), но **вызова в потоке допуска нет ни в одной фазе** (P4.5 детализирована без него) — обязательство висит на P0.15/волне `lsn_` | `phases/P11.md` P11.5 Scope Excluded; `handoff.md` Remaining | незамкнутый контур |
| WI-10 | `Eval_Design.md` §7 п. 5 сам фиксирует, что as-is `Agent_Design.md`/`Eval_Design.md` **не сверялись** при написании (`[as-is не читан]`), и возможное расхождение по порогам `tutor` оставлено «синку канона P7/реализации» — то есть eval-часть инв. 60 никогда не сводилась с as-is | `Eval_Design.md` §7 п. 5 | известная несведённость |
| WI-11 | Канон трактует real-time контур как «feature-флаг поверх `ai_sessions`/`ai_tasks`, **не отдельная миграция-веха**» (§10 Phasing impact) — при greenfield это утверждение ложно: миграция обязательна, потому что базовых таблиц нет | `Database_Schema` §10 | ложная посылка as-is |

---

## §F. Отрицательные результаты (что искали и НЕ нашли)

1. **Машины `ai_sessions`** (перечня статусов и рёбер) — нет ни в одном документе канона.
2. **Механизма проверки инв. 60 и 68–73** в enforcement-реестре — нет (реестр покрывает 74–102).
3. **Пути подбора сегмента `library_assist`** — нет (см. WI-4).
4. **Retention интерактивных сессий и VLM-результатов** — канон не назначает нигде: ни ключа, ни
   политики (проверено: `privacy.*` ключи не содержат ни `ai_session`, ни `vlm`).
5. **Возрастного порога интерактивного AI-репетитора** — нет; есть только `msg.teacher_student_dm_min_age_years`
   (дефолт 13, пол 10) для DM, и `Eval_Design.md` §2 реаффирмирует его как барьер переписки, а не диалога с ИИ.
6. **Носителя факта «раскрытие „это ИИ“ показано»** — нет; правило есть, доказательства нет.
7. **Носителя оценки иностранного получателя, уведомления РКН и DPA** — во всей схеме (~140 таблиц)
   нет ни одной таблицы под обязанности оператора при трансграничной передаче.
8. **Упоминаний ЕБС/572-ФЗ в `Legal_Compliance.md`** — 0 (проверено grep'ом по документу).
9. **Упоминаний интерактивного курса как сущности** — `crs_courses`/`crs_progress`/`crs_steps`
   описаны как as-is репетиторского контура M7 (`tut_students`), к контент-движку `cnt_`/`vid_` не
   привязаны; волна `crs_` адресата не имеет.
10. **Загрузки `lib_`-RAG в интерактив** — док 13 §4 требует «`lib_`-RAG действующего учебника» как
    вторую опору уровня 2, но волны `lib_` в плане нет вовсе; ни один item её не создаёт.

---

## §G. Что фаза обязана взять готовым (границы переиспользования)

| Артефакт | Производитель | Как используется P14 |
|:--|:--|:--|
| `AgentRunner`, `LlmPort`, `MeteringPort`, `CreditGate`-вызов, слот идемпотентности, sweep | **P8.3** | без дельты — единственная поверхность запуска |
| `AgentRegistry` + `AgentDefinition` (`subjectTypes[]`, `hardFloor`, `entitlementSlug`) | **P8.2** | регистрация `tutor` и `tutor_realtime_media` |
| `CrisisReporter` (единственный путь записи `ai_crisis_events`) | **P8.5** | урочный контур как третий источник |
| `idt_knowledge_map` + сервис профиля + `#[PersonalData]` | **P8.6** | обновление профиля по результату сессии |
| `KbResolverPort`/`KbResolver` (детерминированная резолюция, кэш, трассировка) | **P11.2** | инъекция базы знаний уровня 0 |
| `TopicResolutionPort`, `PretrainingGate`, `idt_knowledge_map.kb_topic_id` | **P11.5** | привязка сессии к теме, уровень 1 |
| `VideoGenAdapter`/`TtsAdapter`, `ProviderRegistry` с `residency`, `CrossBorderTransferGate` | **P12.3** | расширение на интерактивный контур |
| `cnt_modules`/`vid_assets`/`cnt_courses.kb_entry_id`, гейты публикации | **P12.1/P12.5** | библиотека режима `library_assist` |
| Машинная граница правового класса данных (arch-тест) | **P13.9** | тиражируется на голос и медиапоток |
| `StateMachinePort`, `SettingsPort`, `AuditPort`, outbox | **P1.4/P1.5** | FSM сессии, ключи, аудит, события |
| `ConsentService` (append-only, latest-wins) | **P2.6** | консент-лестница интерактива |
| `AttachableRegistry`, `att_files`, механизм платформенного пола retention | **P5.1/P5.4** | (не используется для записей — см. границу фазы) |

---

## §H. Источники разведки

- `docs/03_Dev/Database_Schema (Edufy).md` — §1 (as-is DDL `ai_sessions`/`ai_vlm_results`/`lsn_*`/`idt_consents`), §9.2 (additive-дельты), §9.6 (инв. 59–73), §9.7–§9.9, §10.
- `docs/03_Dev/Agent_Design.md` — §1 сводный реестр 8 агентов, §2.7 `tutor`, §3 side-effect × confirmation, §Voice loop.
- `docs/03_Dev/Eval_Design.md` (= `11_EVAL_SAFETY.md`) — §1 eval-набор, §2 guardrails детей, §3 роли кризис-уведомления, §5 сигналы деградации, §7 открытые вопросы.
- `plans/EDUFY-2/root/10_design/15_REALTIME_TUTOR.md` — целиком.
- `plans/EDUFY-2/root/10_design/09_VOICE_LOOP.md` — целиком.
- `plans/EDUFY-2/root/10_design/13_KNOWLEDGE_BASE.md` — §4 (как агент читает kb), §5 (педмодель 0/1/2), §6 (инварианты a–d).
- `plans/EDUFY-2/root/10_design/14_CONTENT_PIPELINE.md` — §1.9 (`vid_assets`), §4 (provider-абстракция).
- `plans/EDUFY-2/20_research/R-08_content-legal.md` — §c (152-ФЗ для видео-диалога с ребёнком), L6, L10.
- `plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` — реестр гейтов (G4 — биометрия видео-диалога), §Ф3.
- `~/projects/packages/loqum/plans/LOQUM-DEV/{plan.md,handoff.md}` + `git log` — состояние смежного пакета (READ-ONLY).
- `plans/2026.08.06-EDUFY-BUILD/phases/{P8,P9,P11,P12,P13}.md` — произведённое предыдущими фазами.
