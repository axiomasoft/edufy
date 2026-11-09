---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - agentic
  - architecture
  - llm
  - v2
created: 2026-06-10
updated: 2026-07-08
---

> Производная проекция канона (снимок 2026-07-08). Нормативный источник — docs/03_Dev/design/07_AI_AGENTS_REGISTRY.md, docs/03_Dev/design/08_AI_AGENT_LAYER.md, docs/03_Dev/design/09_VOICE_LOOP.md, docs/03_Dev/design/10_AI_DATA_CONTRACT.md.

# 🤖 Agent Design — AI-агенты платформы v2

> [!info] Связанные документы
> ← [[Архитектура и стек]] | ← [[ИИ-ядро и педагогика]] | ← [[API_Endpoints (Edufy)]] | → [[Eval_Design]] | → [[Security_Design]]

> [!note] v2 (2026-07-08) — перенесено механически из vault-плана EDUFY (`plans/EDUFY/10_design/07_AI_AGENTS_REGISTRY.md` + `08_AI_AGENT_LAYER.md` + `09_VOICE_LOOP.md` + `10_AI_DATA_CONTRACT.md`, фаза P5, 2026-07-08), консолидировано 4 разделами. Полностью заменяет предыдущее содержимое (v1 — FSM ИИ-репетитора как единственного агента; история в git). v2 расширяет модель на реестр из 8 агентов платформы (M8), из которых репетитор (`tutor`) — один из агентов, как встроен as-is репетиторский контур M7.

## Реестр агентов

> Источник: `plans/EDUFY/10_design/07_AI_AGENTS_REGISTRY.md` (P5.1, D22). Консолидирует правду об агентах, ранее размазанную по `01_CONCEPT.md §5`, `DP-06_ai-agents.md`, `05_CAPABILITY_MAP.md §8/§17.4`, `20_research/R-03_ai-agents-edu.md`.

### 1. Сводный реестр (8 агентов)

| Код | Автономия | Инициаторы | Получатели | Subject / целевая таблица | Кредиты | `confirm_required` | Hard-floor? | Источник |
|:--|:--|:--|:--|:--|:--|:-:|:-:|:--|
| `homework_check` | **confirm** (учитель) | ученик (сдача) / `auto_on_submit` | учитель → (после подтверждения) ученик/родитель | `jrn_submissions` → `jrn_marks` | да | true | **ДА** | CONCEPT §5 · DP-03 §2.2 (формализовано) · DP-06 сц. 1–3 |
| `lesson_summary` | auto (`draft_review_window` — мягкий гейт) | система (по завершении урока) | родитель/ученик/учитель (`audience`) | `ai_lesson_summaries` | да | false | нет — configurable-кандидат | CONCEPT §5 · DP-06 сц. 8/D-4 · R-03 расхождение закрыто настройкой |
| `report_dictation` | **confirm** (two-phase) | учитель (голос, Loqum-сессия) | учитель (подтверждает intent+текст) | `ai_tasks.subject=NULL`→routed→`tch_reports`/`jrn_behavior_notes`/`soc_posts` | да | true | **ДА** (two-phase, паттерн AgenTools/FlexCRM) | CONCEPT §5 · DP-06 сц. 9/D-1 · A-03 |
| `recommendations` | auto-генерация, платная выдача | система | родитель (premium-gate) | `ai_recommendations` | да | false | нет — configurable-кандидат | CONCEPT §5 · DP-06 сц. 10/инв. 45 · R-03 Направление 3 |
| `moderation` | auto (скрытие) + confirm (санкции) | система (на публикацию контента) | модератор (для санкций) | `mod_reports`, `msg_messages`/`soc_posts`.`moderation_status` | да (дёшево) | mixed (false→hide, true→sanction) | **ДА** (уже закрыто DP-04) | CONCEPT §5 · DP-06 §0 (стык формализован DP-04) |
| `crisis` | auto-алерт человеку | система (детекция синхронно) | адресаты кризис-уведомления (роли → [[Eval_Design]] §Роли кризис-уведомления) | `ai_crisis_events` (полиморфный `source_type/source_id`) | включено в базу | false (никогда через `awaiting_confirmation`) | **ДА** (fail-open) | CONCEPT §5 · DP-06 сц. 11/инв. 39 · R-03 Character.AI/Forbes |
| `tutor` | auto (родительское согласие/consent-gate) | ученик (сессия репетиторства) | ученик (hint-only) | `ai_sessions`/`ai_vlm_results` (as-is, **вне `ai_tasks`**) | да (основной драйвер) | N/A — не проходит через `ai_tasks`-lifecycle | **ДА** (consent-gate, отдельная ось) | CONCEPT §5 · DP-06 §0 находка (два контура) · R-03 Character.AI/UNESCO |
| `school_copilot` | assist (Q&A) / confirm (черновики приказов/новостей) | директор/админ | директор/админ (Q&A); (после confirm) публикация в домен | Q&A: нет домен-строки (ephemeral) · draft-write: напр. `soc_posts` (`author_id=NULL`, `ai_task_id`) | да | mixed (false→assist, true→draft-write) | нет — configurable-кандидат | CONCEPT §5 · DP-06 сц. 12 · `02_DATA_MODEL §3.6` (`soc_posts.ai_task_id`) |

Включение любого агента школе — через `features`/`feature_subscribables`
(slug = код агента), не отдельным механизмом (`02_DATA_MODEL.md §3.10`).

### 2. По-агентно

#### 2.1 `homework_check` — Проверка ДЗ

**Сценарий:** ученик сдаёт (`jrn_submissions`) → `ai_tasks(agent_code=
homework_check, confirm_required=true)` разбирает ошибки, готовит черновик
оценки (`jrn_submissions.ai_feedback`/`ai_suggested_value`) → учитель видит,
принимает/правит/отклоняет → при подтверждении `jrn_marks` создаётся атомарно
с переходом `confirmed` (DP-06 §2.1 сц. 1–3; DP-03 §2.2 — форма стыка).
**Обоснование автономии (R-03):** «даже численная оценка объективно верного
ответа не должна публиковаться без учителя там, где есть частичный
балл/многошаговость»; для чисто бинарной механической проверки рынок (Учи.ру,
Яндекс Нейроквизы) допускает auto — но фундамент сознательно не сужает
`confirm` для этого случая (не переоткрывается здесь, R-03 §Секция автономии).
Anti-pattern-урок применён: Turnitin-кейс («единичный AI-скор — не оракул»)
и K-12 grading pilot («числовая оценка без рубрики — недоверие») — оба
подтверждают, что `confirm` обязателен именно для содержательной оценки.
**Teacher-time до/после:** качественно — экономия на первичном разборе ошибок
(автоматический разбор вместо ручной проверки каждой сдачи), время учителя
переносится с «проверить» на «подтвердить/поправить» (конкретные минуты —
`[UNVERIFIED]`, источника нет).
**Entitlement-slug:** `homework_check`.

#### 2.2 `lesson_summary` — Выжимка занятия

**Сценарий:** система генерирует резюме занятия (`ai_lesson_summaries`) с
`visibility_status=draft`; по истечении окна `ai.summary_review_window_hours`
без вмешательства учителя — авто-публикация (`draft_review_window`); учитель
может отредактировать/скрыть до истечения окна (DP-06 сц. 8/D-4).
**Обоснование автономии (R-03):** рыночный доминирующий паттерн «draft, then
edit» — тьютор/учитель обычно видит и может поправить текст перед отправкой.
Это расхождение с исходным фундаментальным дефолтом (`immediate`) уже
**закрыто настройкой**, не пересматривается здесь: платформенный дефолт
изменён `immediate → draft_review_window` (DP-06 D-4, `02_DATA_MODEL.md
§3.12`) — мягкий гейт через `visibility_status` домен-таблицы, НЕ через
`ai_tasks`-confirm (агент остаётся `autonomy=auto` в реестре).
**Teacher-time до/после:** качественно — устраняет ручное написание резюме
для родителя, оставляя учителю только опциональную правку в окне ревью
(`[UNVERIFIED]` — цифр нет).
**Entitlement-slug:** `lesson_summary`.

#### 2.3 `report_dictation` — Диктовка отчёта

**Сценарий:** учитель диктует через Loqum-сессию → `ai_tasks(agent_code=
report_dictation, subject=NULL, confirm_required=true)` структурирует
транскрипт и определяет `route_to ∈ {tch_reports, jrn_behavior_notes,
soc_posts}` → учитель видит распознанный intent и текст, может поправить оба
→ подтверждение создаёт строку в целевой таблице с `ai_task_id` (DP-06 сц. 9).
**Обоснование автономии (R-03):** «полностью подтверждён — universally
editable-draft паттерн у всех teacher-copilot инструментов» — нет
расхождения с фундаментом.
**Teacher-time до/после:** качественно — заменяет ручной набор отчёта голосовой
диктовкой, учитель тратит время на подтверждение структуры, не на печать
(`[UNVERIFIED]` — цифр нет). Операционная зависимость: реализация модуля
привязана к готовности профиля Loqum STT-only (`[зависит от Loqum P0.6/P2]`,
детализация — «Voice loop» ниже, здесь не решается).
**Entitlement-slug:** `report_dictation`.

#### 2.4 `recommendations` — Рекомендации обучения

**Сценарий:** система анализирует траекторию (`evidence`: knowledge_map/marks/
attendance/summaries) → `ai_recommendations(status=draft, is_premium=true)`
создаётся `completed`-задачей без confirm → публикация родителю
(`draft→published`) проверяет entitlement В МОМЕНТ публикации, не генерации
(DP-06 сц. 10/инв. 45).
**Обоснование автономии (R-03):** «подтверждён рыночными аналогами (Khanmigo
Family, AppAcademia) — генерация и выдача без обязательного учительского
ревью» — нет расхождения.
**Teacher-time до/после:** не применимо к учителю (продукт для родителя) —
качественно снижает нагрузку на классного руководителя по составлению
персональных рекомендаций вручную (`[UNVERIFIED]`).
**Entitlement-slug:** `recommendations`.

#### 2.5 `moderation` — Модерация контента

**Сценарий:** пре-скрин публикуемого контента (`msg_`/`soc_`) — auto-скрытие
при высоком риске, эскалация человеку для санкций (`mod_reports`); контракт
уже формализован доменным проходом DP-04 (P3.4) — здесь только проекция в
реестр, без переоткрытия механики.
**Обоснование автономии (R-03):** «косвенно подтверждён логикой кейса
Character.AI (нужен и авто-слой, и человек для последствий); прямых новых
данных в этом прогоне мало, детальный research платформ вне скоупа P1.3» —
нет данных для расхождения, фундамент не пересматривается.
**Teacher-time до/после:** не применимо к учителю напрямую — снижает нагрузку
модератора/классного руководителя на ручной просмотр каждого поста
(`[UNVERIFIED]`).
**Entitlement-slug:** `moderation`.

#### 2.6 `crisis` — Кризис-детекция

**Сценарий:** as-is `ai_crisis_events`, расширенный DP-04 D-1 (полиморфный
`source_type/source_id`) на соцсеть/мессенджер сверх урока — детекция
синхронна, auto-алерт человеку БЕЗ прохода через `awaiting_confirmation`
(DP-06 инв. 39). Опциональная аудиторская связь `ai_task_id` (DP-06 D-2) —
не гейт.
**Обоснование автономии (R-03):** «полностью подтверждён и усилен —
Forbes-репорт (AI-тьюторы выдавали опасные советы) прямо показывает цену
пропуска; эскалационная лестница рынка совпадает с FSM Edufy» — «фундамент
уже консервативнее многих независимых рекомендаций». Character.AI-кейс
(множественные иски, запрет открытого чата до-18) — прямое обоснование
fail-open-безусловности от человеческого ревью.
**Teacher-time до/после:** не применимо — цель контура не экономия времени, а
безопасность; задержка кризис-уведомления недопустима ни при каких
обстоятельствах (роли и SLA-число — [[Eval_Design]] §Роли кризис-уведомления,
здесь не решается).
**Entitlement-slug:** `crisis` (включено в базу, не отдельный биллинг-объект).

#### 2.7 `tutor` — AI-репетитор

**Сценарий:** as-is сессии репетиторства (`ai_sessions`/`ai_vlm_results`) —
голос+VLM-контроль тетради, hint-only архитектура (не даёт готовый ответ).
**Находка (DP-06 §0, не переоткрывается здесь):** это отдельный,
ДО-фундаментальный AI-контур — НЕ проходит через `ai_tasks`-lifecycle вовсе
(нет двухфазного подтверждения по природе — VLM-хинты не требуют confirm,
это `assist`-эквивалент вне реестра `ai_tasks`). Слияние с контуром `ai_tasks`
вне скоупа P5.1 (зафиксировано DP-06 §0, не в этом item'е).
**Обоснование автономии (R-03):** «подтверждён (UNESCO: возрастные
ограничения + согласие); Character.AI — кейс того, что бывает при отсутствии
consent-gate/возрастного фильтра — Edufy уже имеет consent-gate в FSM».
Дополнение R-03: периодическое напоминание «это ИИ» в длинных сессиях —
guardrail-механика, адресат [[Eval_Design]], не решается здесь. Forbes-кейс
(опасные советы AI-тьюторов) — прямое обоснование обязательности output-фильтров
([[Eval_Design]]), не автономии как таковой.
**Teacher-time до/после:** не применимо (контур ученик↔AI без учителя в
цикле) — качественно снижает нагрузку на очного репетитора там, где школа
замещает часть занятий AI-контуром (`[UNVERIFIED]`).
**Entitlement-slug:** `tutor`.

#### 2.8 `school_copilot` — Школьный копайлот

**Сценарий:** директор/админ задаёт Q&A-запрос («покажи риски по 7Б») —
`ai_tasks(confirm_required=false)`, FSM напрямую `queued→running→completed`
(assist-режим, нет write-эффекта, только чтение+ответ, DP-06 сц. 12); либо
запрашивает черновик приказа/новости — write-эффект требует `confirm_required
=true` (напр. `soc_posts` с `author_id=NULL`, `ai_task_id`, `02_DATA_MODEL.md
§3.6` «AI-черновик новости»). Что агент ВИДИТ в Q&A-режиме — вопрос гранта,
не схемы (уже решено «Security_Design» §Роли и доступ v2 — capability vs
runtime-scope, не повторяется здесь).
**Обоснование автономии (R-03):** «косвенно подтверждён паттерном
teacher-copilot (editable output, человек решает) — прямых данных по
school-admin copilot не найдено в этом прогоне» — нет данных для
расхождения, дефолт `assist/confirm` фундамента не пересматривается.
**Teacher-time до/после:** качественно — экономит время директора/админа на
ручной сборке аналитики по классу и черновики документов вместо составления
с нуля (`[UNVERIFIED]`).
**Entitlement-slug:** `school_copilot`.

### 3. Матрица «автономия × тип действия»

| Тип действия | Пример агента(ов) | Автономия | Проходит через `ai_tasks.confirm`? | Юридически значимо? |
|:--|:--|:--|:-:|:--|
| Чтение/ответ без записи (assist) | `school_copilot` (Q&A) | assist | нет (`confirm_required=false`, прямой `running→completed`) | нет — write-эффекта нет |
| Auto-генерация в draft с мягким окном ревью | `lesson_summary` | auto (мягкий гейт) | нет — гейт через `visibility_status` домен-таблицы, не `ai_tasks` | нет — контент, не оценка/санкция; окно ревью снижает риск |
| Auto-генерация с premium-gate на публикацию | `recommendations` | auto | нет — гейт через `feature`-entitlement при публикации | нет — рекомендация, не решение о ребёнке |
| Auto-действие с немедленным эффектом (техническая проверка/скрытие) | `moderation` (hide) | auto | нет | пограничная — эффект обратим (скрытие, не санкция) |
| Confirm-запись с содержательным весом | `homework_check`, `report_dictation`, `moderation` (sanction), `school_copilot` (draft-write) | confirm | ДА — `awaiting_confirmation → confirmed`, домен-действие атомарно с переходом | **ДА** — оценка/санкция/официальная публикация требуют человека |
| Auto-алерт без домен-write, вне `ai_tasks`-confirm | `crisis` | auto-alert | нет, никогда через `awaiting_confirmation` (инв. 39, fail-open) | **ДА, но противоположный полюс** — задержка ради подтверждения сама по себе юридический/репутационный риск (Forbes/Character.AI) |
| Ассист вне `ai_tasks`-lifecycle (репетиторский контур) | `tutor` | auto (consent-gate) | нет — параллельный as-is контур | пограничная — consent-gate обязателен, но не write-эффект в смысле журнала |

**Вывод:** юридически значимое доменное действие (оценка в `jrn_marks`,
санкция в `mod_reports`, официальная публикация от имени школы) — **только**
через `confirm_required=true` и атомарный переход `awaiting_confirmation →
confirmed`; единственное сознательное исключение из общего правила «выше
риск → строже контроль» — `crisis`, где строгость реализуется НЕ через
подтверждение (задержка недопустима), а через безусловность auto-алерта
(инв. 39 — кризис-алерт сам не является «действием над данными ребёнка», а
сигналом человеку, поэтому не противоречит правилу).

### 4. Hard-floor vs configurable-кандидаты

**Hard-floor (платформенный инвариант, НЕ настройка):**

- `homework_check` — `confirm` обязателен, «оценка без confirm» запрещена
  платформенно (не настройкой школы) — `01_CONCEPT.md §5`, инв. 1/13.
- `moderation` — `auto`(hide) + `confirm`(sanction) — уже закрыто DP-04,
  здесь только подтверждается неизменность.
- `crisis` — `auto`-алерт, никогда через `confirm` (fail-open, инв. 39) —
  задержка ради подтверждения сама создаёт риск (R-03 Forbes/Character.AI).
- `report_dictation` — `confirm` (two-phase) обязателен как паттерн
  AgenTools/FlexCRM для любого write-эффекта диктовки.
- `tutor` — consent-gate обязателен (отдельная ось от `ai_tasks.confirm`,
  но так же не подлежит school-level ослаблению — R-03 Character.AI).

**Configurable-кандидаты (гипотетически могли бы стать school-level
`set_`-ключом, но НЕ являются им сегодня):**

- `lesson_summary` — уже частично configurable через `ai.summary_publication`
  (school может выбрать `immediate`), но САМА автономия агента (`auto`) —
  платформенный дефолт, не предмет per-agent override.
- `recommendations`, `school_copilot` — автономия фиксирована в реестре
  `ai_agents.autonomy`, без запроса пилотов на релаксацию/ужесточение
  (DP-06 §5.1).

**Отрицательный вердикт autonomy-override:** `ai_agents.autonomy` **остаётся
полем ПЛАТФОРМЕННОГО реестра**, не school-level `set_`-ключом. Обоснование
(DP-06 §4.2, не пересматривается): для `homework_check`/`moderation`/`crisis`
это уже HARD floor (аналог D13); для `lesson_summary`/`recommendations`/
`report_dictation`/`school_copilot` пилотные школы пока не запрашивали
per-school релаксацию — решено НЕ превращать это превентивно в настройку
(D16 закрывает РЕАЛЬНЫЕ развилки, не гипотетические). Триггер пересмотра:
явный запрос пилотной школы (зафиксировано как открытый вопрос DP-06 §5.1).

### 5. Открытые вопросы (реестра)

1. Формальная сверка контрактов AgenTools (D4) — не решается здесь (реестр
   агентов не архитектура tools) → **см. «Агентный слой» §7 ниже**.
2. Точный список ролей-получателей кризис-уведомления → **[[Eval_Design]]**.
3. Числовые пороги `mod.ai_prescreen_thresholds` → **[[Eval_Design]]**.
4. ESTIMATE стоимости ДО подтверждения на экране `awaiting_confirmation`
   (DP-06 §5.2) — продуктовый вопрос UI/биллинга, не автономии → реализация.
5. Retry-политика (DP-06 §5.3) — UX/автоматика, не автономия → реализация.

---

## Агентный слой

> Источник: `plans/EDUFY/10_design/08_AI_AGENT_LAYER.md` (P5.2, D22). Проектирует слой «доменные tools Edufy ↔ AgenTools-контракты ↔ `ai_tasks`-журнал» поверх реестра агентов (§«Реестр агентов» выше). Формализует D4-сверку (план EDUFY): Edufy не заводит третий agent-runtime, а потребляет контракты AgenTools — **сейчас** как язык/маппинг (contract-target), **позже** как готовый PHP SDK (после AgenTools P2).

### 0. Источники и D4-сверка (актуальный статус AgenTools P0)

Проверка актуального статуса AgenTools P0 (обязательна перед реализацией):
статус на 2026-07-08 — **только P0.1 закрыт** (репозиторий-скелет + линтер, НЕ
контент спеки). P0.2–P0.11 (research-пины библиотек, 6 нормативных доков D6 —
Action Lifecycle/Confirmation Protocol/Scenario Schema/Audit Event
Schema/Idempotency Model + overview, fixtures, кросс-ревью, vault-синк) — ещё
не начаты. Подтверждает допущение D22 плана EDUFY: «AgenTools P0 не начат» —
верно и на момент exec P5.2. Этот item опирается на `AGENTOOLS/00_MASTER_
PLAN.md §5–§6` как на наиболее авторитетный текущий источник контракта — при
расхождении с будущей формальной спекой (после P0.2–P0.11 AgenTools) переоткрытие
неизбежно, зафиксировано как риск §7 ниже.

**D4-сверка (вывод):** конвергенция подтверждена на уровне НАМЕРЕНИЯ, не кода.
`ai_tasks` (DP-06) и AgenTools Confirmation Protocol (D6②) уже описывают одну и
ту же машину (two-phase prepare→preview→commit); `ai_tasks.confirm_required`
и D7 side-effect model (`read|draft|write|irreversible` ×
`none|confirm|double_confirm`) — совместимые словари, не идентичные термины.
Edufy НЕ ждёт AgenTools P0 для проектирования домена (схема v2 заморожена,
P4 терминальна) — реализует контракты СВОИМ кодом уже сейчас (см. §5), с
явной точкой замены на PHP SDK, когда он появится (AgenTools P2).

**Архитектурная развилка (важно):** AgenTools §5.5 разграничивает реализацию
контрактов между `corex/ai` (PHP, Flex-контур) и `axioma_*` (Dart, Axioma-контур)
— **Edufy НЕ входит ни в один из двух контуров**: репо `~/projects/edufy` —
самостоятельное Laravel 13.8-приложение с AzGuard, НЕ построено на CoreX (в
отличие от FlexCRM) и не Dart/Axioma. Edufy — **третий потребитель** PHP SDK
AgenTools, не через `corex/ai`, а напрямую (composer-зависимость на будущий
приватный AgenTools PHP-пакет). Зафиксировано явно, чтобы реализация не
молчаливо предполагала наличие `corex/ai` в Edufy (его там нет).

### 1. Слои

```mermaid
flowchart TB
  subgraph EDUFY["Edufy (Laravel 13.8, PHP 8.3, AzGuard) — домен"]
    DT["Доменные tools Edufy<br/>(§4: journal.grade_homework, reports.dictate,<br/>moderation.*, social.draft_news, recommendations.generate,<br/>lessons.summarize, crisis.alert, copilot.query)"]
    AD["Тонкий внутренний адаптер контрактов<br/>(§5 — временный, до AgenTools P2)"]
    AT["`ai_tasks` — единый журнал<br/>(FSM + audit + credits, DP-06)"]
    AZ["AzGuard — capability-гранты панели `api`<br/>(Security_Design §5)"]
  end
  subgraph AGT["AgenTools (внешний план, P0 не начат)"]
    SPEC["spec/ — Action Lifecycle · Confirmation Protocol ·<br/>Scenario Schema · Audit Event Schema · Idempotency Model"]
    PHP["PHP SDK (после P2) —<br/>contracts+валидаторы+FSM"]
  end
  DT --> AD
  AD -.->|"сегодня: маппинг словаря D7, не вызов кода"| SPEC
  AD -->|"позже: composer-зависимость, AgenTools P2"| PHP
  DT --> AT
  DT -->|"capability-check при регистрации типа действия"| AZ
  AT -->|"scope-resolve per-run (§6)"| AZ
  V["Голос: Loqum (см. «Voice loop» ниже)"] -.текст.-> DT
```

Читать: сегодня доменные tools Edufy пишут прямо в `ai_tasks` и проверяются
AzGuard-грантами БЕЗ участия AgenTools-кода — тонкий адаптер существует только
как **словарь понятий** (side-effect-алиасы D7, лексика Confirmation
Protocol), не как исполняемая зависимость. Когда AgenTools P2 выпустит PHP
SDK, адаптер заменяется на реальную composer-зависимость без изменения формы
доменных tools (см. §5 построчно).

### 2. Маппинг FSM `ai_tasks` ↔ AgenTools Action Lifecycle / Confirmation Protocol

AgenTools Action Lifecycle: `CREATED → RUNNING → WAITING_INPUT (elicitation) |
WAITING_APPROVAL (preview) | EXECUTING_TOOL → COMPLETED | FAILED_RETRYABLE |
FAILED_TERMINAL | CANCELLED | EXPIRED`. Confirmation Protocol: `prepare(args)→
preview→accept|decline|edit→commit(token)`.

| `ai_tasks.status` | AgenTools Lifecycle-эквивалент | Confirmation Protocol-фаза | Примечание |
|:--|:--|:--|:--|
| `queued` | `CREATED` | — (до `prepare`) | сервис создал task, воркер ещё не забрал |
| `running` | `RUNNING` | `prepare(args)` выполняется | LLM/агент-вызов; на выходе — preview payload |
| `awaiting_confirmation` | `WAITING_APPROVAL` | `preview` показан, ждёт `accept\|decline\|edit` | `ai_tasks.output` = preview payload; `confirmation_token`-эквивалент — сам `ai_tasks.id` + `status` (нет отдельного токена — Edufy проще: сессия УЖЕ идентифицирована id, TTL не нужен, т.к. инв. 43 сознательно НЕ auto-expire `awaiting_confirmation`) |
| `confirmed` | `EXECUTING_TOOL` | `commit(token)` начат | домен-INSERT исполняется в этом переходе |
| `completed` | `COMPLETED` | `commit` завершён | домен-действие durable + credits списаны |
| `rejected` | *(нет прямого эквивалента)* | `decline` | человек отклонил preview целиком |
| `failed` | `FAILED_RETRYABLE` (семантически) / `FAILED_TERMINAL` для конкретной строки | — | Edufy НЕ resume той же строки (retry = НОВЫЙ `ai_tasks`), поэтому конкретная запись терминальна как `FAILED_TERMINAL` |
| `cancelled` | `CANCELLED` | — | subject отозван (инв. 44) |
| *(нет)* | `WAITING_INPUT` (elicitation) | — | Edufy сознательно НЕ использует — `ai_tasks` не моделирует многоходовый диалог с доуточнениями; ephemeral-уточнения `school_copilot` живут в UI-чате вне `ai_tasks` |
| *(нет)* | `EXPIRED` | — | Edufy сознательно НЕ использует — `timeout` sweep → `failed`; долгий `awaiting_confirmation` — корректное бизнес-состояние, не auto-expire |

**Расхождение, зафиксированное явно (не решается здесь, не блокер):**
AgenTools Lifecycle не содержит состояния, эквивалентного `rejected`. Edufy
сохраняет собственное разграничение `rejected` vs `cancelled` — вход для
будущей спеки AgenTools (кандидат: явное `DECLINED`-состояние), флаг — §7.

**Расхождение durable/retry-модели (зафиксировано, совместимо):** AgenTools
D10 предполагает checkpoint-resume той же сессии; Edufy осознанно проще —
retry создаёт НОВУЮ строку `ai_tasks`, не резюмирует старую. Совместимо, т.к.
D10 — деталь SDK-реализации, не обязательное поведение потребителя контракта.

### 3. Таблица side-effect × confirmation (8 агентов, алиасы на D7)

D7: `side_effect: read|draft|write|irreversible` × `confirmation:
none|confirm|double_confirm`. У Edufy сегодня **irreversible нет**.

| Агент | Действие | `side_effect` (D7) | `confirmation` (D7) | Алиас `ai_tasks` | Автономия |
|:--|:--|:--|:--|:--|:--|
| `homework_check` | запись оценки в `jrn_marks` | write | confirm | `confirm_required=true` | confirm (hard-floor) |
| `lesson_summary` | генерация резюме в `ai_lesson_summaries` (draft) | draft | none (мягкий гейт `visibility_status`, не `ai_tasks`-confirm) | `confirm_required=false` | auto (configurable-кандидат) |
| `report_dictation` | структурирование + раскладка по целевой таблице | write | confirm (two-phase) | `confirm_required=true` | confirm (hard-floor) |
| `recommendations` | генерация в `ai_recommendations` (draft, premium-gate на публикации) | draft | none (гейт — entitlement при публикации, не `ai_tasks`-confirm) | `confirm_required=false` | auto (configurable-кандидат) |
| `moderation` — hide | скрытие контента при высоком риске | draft (обратимо, техническое действие) | none | `confirm_required=false` | auto (hard-floor) |
| `moderation` — sanction | санкция в `mod_reports` | write | confirm | `confirm_required=true` | confirm (hard-floor) |
| `crisis` | запись `ai_crisis_events` + auto-алерт человеку | write *(исключение из общего правила — см. ниже)* | **none** (fail-open, инв. 39) | `confirm_required=false`, никогда `awaiting_confirmation` | auto-alert (hard-floor) |
| `tutor` | hint-подсказки | read (assist) | none | *(вне `ai_tasks`-lifecycle — параллельный контур)* | auto/consent-gate (hard-floor) |
| `school_copilot` — Q&A | чтение + ответ, без домен-записи | read | none | `confirm_required=false`, прямой `running→completed` | assist |
| `school_copilot` — draft-write | черновик новости в `soc_posts` (`author_id=NULL`) | draft *(классифицируется как draft, не write)* | confirm *(на уровне `ai_tasks` — да)* | `confirm_required=true` | confirm |

**Исключение `crisis` из общего правила D7 (зафиксировано явно):** обычная
логика D7 «выше риск → строже гейт» дала бы `irreversible`/`double_confirm`.
Фундамент (инв. 39) сознательно инвертирует: `crisis` — единственный агент,
где строгость реализуется через **отсутствие** гейта (задержка ради
подтверждения сама создаёт риск, R-03 Forbes/Character.AI). Зафиксировано
как кандидат-уточнение спеки AgenTools (§7).

**Проверка «нет irreversible»:** ни одно доменное действие Edufy сегодня не
является физически необратимым в терминах D7 (даже санкция модерации/оценка —
редактируемы человеком постфактум через существующие домен-механизмы правки);
`irreversible/double_confirm` в каталоге §4 не используется.

### 4. Каталог доменных tools Edufy

По одному tool на write/draft-эффект агента, имя `<домен>.<действие>`.

| Tool | Агент | `side_effect` | Capability-грант (панель `api`) | Целевая таблица |
|:--|:--|:--|:--|:--|
| `journal.grade_homework` | `homework_check` | write/confirm | `api.journal.submissions.ai_review` | `jrn_submissions` → `jrn_marks` |
| `lessons.summarize` | `lesson_summary` | draft/none | `api.lessons.summaries.ai_generate` | `ai_lesson_summaries` |
| `reports.dictate` | `report_dictation` | write/confirm (two-phase) | `api.reports.dictate` | `tch_reports` / `jrn_behavior_notes` / `soc_posts` (routed) |
| `recommendations.generate` | `recommendations` | draft/none | `api.recommendations.ai_generate` | `ai_recommendations` |
| `moderation.prescreen` | `moderation` (hide) | draft/none | `api.moderation.prescreen` | `msg_messages`/`soc_posts`.`moderation_status` |
| `moderation.apply_sanction` | `moderation` (sanction) | write/confirm | `api.moderation.sanction` | `mod_reports` |
| `crisis.alert` | `crisis` | write/none (исключение §3) | `api.crisis.alert` | `ai_crisis_events` |
| `social.draft_news` | `school_copilot` (draft-write) | draft/confirm | `api.social.posts.ai_draft` | `soc_posts` |
| `copilot.query` | `school_copilot` (Q&A) | read/none | `api.copilot.query` | нет (ephemeral, не пишет домен) |

`tutor` — вне каталога (параллельный as-is контур `ai_sessions`, слияние с
`ai_tasks`/tools-моделью не в скоупе). Все Capability-слаги, кроме двух
примеров из Security_Design §5 (`api.journal.submissions.ai_review`,
`api.reports.dictate`), **предложены этим item'ом впервые** — их фактическое
создание в AzGuard-конфиге относится к реализации, не к дизайну.

### 5. Contract-target сейчас / SDK-swap позже — построчный фоллбэк

| # | Что | Сейчас (contract-target) | Позже (AgenTools P2+) |
|:-:|:--|:--|:--|
| 1 | Side-effect модель (D7) | Edufy классифицирует свои 9 tools по словарю `read/draft/write/irreversible` × `none/confirm/double_confirm` (§3–§4) как ОБЩИЙ ЯЗЫК с будущим SDK — без импорта кода AgenTools | PHP SDK предоставит типизированные enum/валидаторы вместо ручной таблицы §3 |
| 2 | Confirmation Protocol (two-phase) | Реализовано СВОИМ кодом через `ai_tasks` FSM — `awaiting_confirmation`≈preview, `confirm`≈commit; нет `confirmation_token`/TTL | PHP SDK даст готовый `prepare/preview/commit`-контракт с токеном/TTL — Edufy МОЖЕТ мигрировать (не обязана) |
| 3 | Action Lifecycle FSM | `ai_tasks.status` (8 значений) — самостоятельная, уже верифицированная FSM; §2 этого дока — только МАППИНГ для сверки словаря, не замена | AgenTools Lifecycle остаётся референсом; полный переход на чужую FSM не планируется |
| 4 | MCP wire-протокол (D3) | НЕ используется — сегодня нет внешнего MCP-клиента, вызывающего Edufy-tools по сети; LLM-вызовы идут напрямую из доменного PHP-кода к провайдеру | Когда потребуется межпродуктовый доступ — обернуть каталог §4 в реальный MCP-сервер поверх PHP SDK; сегодня нет такого потребителя (YAGNI) |
| 5 | Scenario Schema (многошаговые цепочки) | НЕ используется — все 9 tools §4 однооперационны, нет декларативных цепочек `extract→clarify→save` уровня FlexCRM | Если появится многошаговый сценарий — либо `ai_tasks` расширяется процессно, либо ждать Scenario Runner SDK |
| 6 | Elicitation (уточняющие вопросы) | НЕ используется на уровне `ai_tasks` — ephemeral-уточнения `school_copilot` живут в UI-чате | AgenTools D4 (MCP elicitation form-mode) — кандидат для будущего Scenario Runner |
| 7 | Реализующий контур | Edufy — самостоятельный Laravel-код (не `corex/ai`, не `axioma_*`) — тонкий внутренний адаптер = ЭТОТ документ + существующий доменный код `ai_tasks`-сервиса, БЕЗ отдельного класса-адаптера в коде сегодня | Прямая composer-зависимость на приватный `agentools/php`-пакет (после AgenTools P2); замена — точечная (FSM/таблицы БД не меняются) |
| 8 | Идемпотентность | Реализовано СВОИМ индексом (частичный уникальный `(agent_code, subject_type, subject_id)` на нетерминальные статусы) — уже эквивалент AgenTools Idempotency Model на уровне субъекта | SDK может предложить более общий idempotency-key формат для многошаговых сценариев — неприменимо, пока нет цепочек |
| 9 | Audit Event Schema | `ai_tasks` уже покрывает аудит (вход/выход/статус/подтверждение/токены/кредиты) — своя схема, не формат AgenTools D6④ | Возможна конвертация в формат AgenTools Audit Event Schema, если появится кросс-продуктовый аудит-дашборд экосистемы |

**Итог фоллбэка:** Edufy реализует ПОЛНОЕ покрытие функциональности (FSM +
confirmation + idempotency + audit) собственным кодом уже сегодня, используя
словарь AgenTools (D7 side-effect, Lifecycle-имена) как понятийный МОСТ для
будущей сверки — не как исполняемую зависимость.

### 6. Агент как субъект доступа per-run

Наследует «Security_Design §Роли и доступ v2» без пересмотра, с проекцией на
каталог §4:

- Агент НЕ имеет постоянного школьного членства/AzGuard-роли — при каждом
  вызове tool'а из §4 domain-сервис резолвит `school_id`/`student_id`/
  `subject` из `ai_tasks`-записи (или её эквивалента до создания — для
  `queued`), не из предварительно назначенной роли.
- Capability (что агенту разрешено) — статический грант панели `api` по коду
  агента (столбец 4 таблицы §4), проверяется один раз на тип действия.
- Scope (к каким данным именно) — доменный сервис проверяет принадлежность
  `subject` заявленной школе/ученику ПЕРЕД вызовом LLM/tool'а; AzGuard не
  участвует в этой проверке (row-level поверх capability).
- MCP-профиль (D3 AGENTOOLS), если/когда реализуется (§5 п.4) — это тот же
  принцип на транспортном уровне.
- `jrn_marks` физически недоступен агенту напрямую (нет capability в реестре)
  — `journal.grade_homework` (§4) пишет только через `confirm→confirmed`-
  переход `ai_tasks`, что и есть единственный путь.

### 7. Открытые вопросы (агентного слоя)

1. Расхождение FSM `rejected` vs AgenTools `decline`/`CANCELLED` (§2) — не
   решается здесь; кандидат-уточнение для AgenTools P0.2–P0.11.
2. Классификация `crisis` как write/none-исключение из D7 (§3) — валидный
   локальный выбор Edufy, потенциальный вход для уточнения таблицы D7 AgenTools.
3. Момент и решение о реальной MCP-обёртке каталога §4 — не продуктовый
   вопрос, вопрос реализации/roadmap.
4. Точное будущее имя/API PHP SDK-классов, которые заменят тонкий адаптер —
   зависит от AgenTools P2 (не начат).
5. `school_copilot` черновики «приказов» — сегодня в схеме v2 есть только
   `soc_posts.ai_task_id` как целевая таблица AI-черновика; отдельной таблицы
   «приказов» в `Database_Schema (Edufy)` нет — не вводится как схемная дельта
   здесь, зафиксировано как пробел.

---

## Voice loop

> Источник: `plans/EDUFY/10_design/09_VOICE_LOOP.md` (P5.3, D21/D22). Проектирует два голосовых сценария на контракте Loqum — репетиторство (as-is, M7) и диктовка отчёта учителем (M5) — и фиксирует границу «Loqum отдаёт транскрипт, Edufy/AgenTools структурирует и раскладывает». Не проектирует внутренности Loqum (чужой план) и не вводит схемных полей (`external_session_id` уже в v2, DP-06 D-1).

### 1. Контур репетиторства (M7, as-is)

**Сценарий.** Ученик открывает урок-репетитора → Edufy создаёт Loqum-сессию
через `POST /v1/sessions` с `host.context` под зарегистрированную схему
`edufy.lesson@N` (`lesson_id`/`student_id`/`book_id`/`page_id`) → диалог
голос↔ИИ с интерактивными командами по странице учебника
(`edufy.draw_arrow@1`/`edufy.highlight_region@1`/`edufy.show_hint@1`).
Автономия — `auto` (родительское согласие, consent-гейт, juvenile-consent
паттерн).

**Что работает сегодня (код):**

| Часть контракта | Статус |
|:--|:--|
| Session API v2 (создание/context-update/close), `host.context` под schema | код (Loqum P1.4) |
| Event-протокол (47 типов, codegen SSOT, round-trip тесты) | код (Loqum P1.2) |
| Turn detection (Silero VAD in-process + smart-turn v3.2 за OFF-флагом) | код (Loqum P1.5) |
| Echo-вертикаль (звук туда-обратно поверх `client-core`/`LoqumTransport`) | код (Loqum P1.6) |

Итог: сквозной PoC голосового канала (звук идёт, turn-taking работает) —
**достаточно для демонстрации, недостаточно для продукта**.

**Что заблокировано (план, не код):**

| Часть контракта | Блокирующая фаза LOQUM-DEV |
|:--|:--|
| Реальные STT/LLM/TTS-провайдеры (Yandex/Sber, ADR-004) `[зависит от Loqum P0.6]` | P2, заблокировано внешним P0.6 (квоты/ключи владельца Loqum — вне контроля EDUFY) |
| Запись/экспорт сессии (`GET /export`, `/timeline`, `POST /clips`) `[зависит от Loqum P3]` | P3, не начато |
| Интерактивные команды по пословному таймлайну (шов №2, `sync.audio_ms` якорь на TTS-таймлайне) `[зависит от Loqum P2]` | зависит от шва №2 (TTS aligned transcript), не реализован |
| Registry публикации схем/команд (`PUT /v1/projects/{id}/schemas`) — хранение `edufy.lesson@N` `[зависит от Loqum P2/P3]` | P2/P3, контракт есть, хранилище нет |
| Публичный `@loqum/sdk` для host-фронтенда `[зависит от Loqum P2.4]` | P2.4, сегодня пустой skeleton |

Без реальных провайдеров модуль 4 не может уйти дальше PoC: **репетитор без
STT/LLM/TTS — это не репетитор**, а демонстрация транспорта. Это операционный
риск таймлайна, не архитектурный — контракт (host-payload, event-протокол)
Edufy проектировать может и должен уже сейчас, реализацию блокирует внешний
гейт.

### 2. Контур диктовки (M5, «как во FlexCRM»)

**Сценарий** (переиспользует sequence «Агентный слой» §2.3 целиком —
голос-специфика без повторного изобретения):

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

Учитель диктует отчёт (урок/период/инцидент/родительское собрание,
`tch_reports.kind`) → Loqum-сессия завершается → транскрипт (`stt.final`
события) поступает в `ai_tasks(agent_code=report_dictation)` с
`external_session_id=Loqum.session_id` (корреляция для аудита/дедупликации
диктовки, без FK — Loqum внешний сервис, паттерн `bil_payments.external_id`)
→ агент-структуризатор определяет `route_to ∈ {tch_reports, jrn_behavior_notes,
soc_posts}` + формирует `structured_draft` → учитель подтверждает (видит и
intent, и текст, может поправить оба) → `confirmed` создаёт строку в целевой
таблице с `ai_task_id` → `completed` → списание кредитов.

Автономия — `confirm`, two-phase (паттерн AgenTools/FlexCRM) — консистентно
с «Реестр агентов»/«Агентный слой» (hard-floor `report_dictation`, side-effect
`write`).

**Профиль STT-only.** Диктовка — однонаправленный поток (учитель говорит,
агент не отвечает голосом в реальном времени), в отличие от двустороннего
диалога репетитора (§1). Технически это НЕ отдельный протокол — тот же
event-протокол/Session API, `turn_policy`/`constraints` profile model допускают
подавление TTS-фазы — но **явного профиля «STT-only, без ответа агента» в
спеках Loqum нет**: Session API и profile model спроектированы вокруг
двустороннего диалога с барж-ином. Диктовка реализуема уже сегодня контрактно
(не запрещена), но не обкатана Loqum-стороной — операционный, не
архитектурный риск для модуля 5.

### 3. Граница Loqum↔Edufy

**Loqum отдаёт только транскрипт** — через event-протокол (`stt.final`
события в реальном времени) или через экспорт (`GET /export`, P3 LOQUM-DEV,
не готов). Loqum НЕ знает про `route_to`, `tch_reports`/`jrn_behavior_notes`/
`soc_posts`, `ai_tasks`-журнал, кредиты или AzGuard-гранты — это всё **вне
периметра Loqum** (структурирование текста другой нейросетью и раскладка по
системе через MCP — вне периметра Loqum).

**Структурирование + MCP-раскладка — Edufy/AgenTools-слой** (не Loqum):

| Ответственность | Кто |
|:--|:--|
| Голосовой транспорт, turn-taking, event-протокол, `host.context` | Loqum |
| STT-транскрибация (провайдер) | Loqum (заблокировано P0.6 для §1; для §2 — тот же провайдер-пайплайн, тоже блок) |
| Определение `route_to` (intent-роутинг) + структурирование драфта | Edufy — агент `report_dictation`, не Loqum |
| Two-phase confirm, запись в целевую таблицу, аудит, кредиты | Edufy — `ai_tasks`-журнал + AzGuard-гранты |
| Интерактивные команды репетитора (`draw_arrow`/`highlight_region`/`show_hint`) | Loqum-контракт (profile model), Edufy — только регистрация schema/payload |

Явно: Loqum host-агностичен по дизайну (`ADR-011_Generic_Host_Payload`) —
Edufy-специфика живёт в `host.context` по зарегистрированной схеме, не в коде
платформы Loqum. Нарушение этой границы (например, попытка структурировать
внутри Loqum) — scope creep, зафиксированный запрет.

### 4. Запросы к LOQUM-DEV

| # | Запрос | Приоритет | Зависимый модуль EDUFY | Фаза LOQUM-DEV |
|:-:|:--|:--|:--|:--|
| 1 | Профиль «одностороннего STT-потока» (диктовка без TTS-ответа) — явный `turn_policy`/флаг режима | Высокий | M5 (диктовка отчётов) | P2/P3 или отдельный ADR |
| 2 | STT/LLM/TTS-провайдеры (Yandex/Sber, ADR-004) | Критический (блокирует продукт) | M4 (репетитор) + M5 (диктовка — тот же пайплайн) | P2, заблокировано внешним P0.6 |
| 3 | Запись/экспорт сессии (`/export`, `/timeline`, `/clips`) | Средний | M6 (AI-выжимка занятия родителю — нужен транскрипт+таймлайн) | P3 |
| 4 | Registry публикации схем/команд/профилей (`PUT /v1/projects/{id}/schemas`) | Средний | M4 (регистрация `edufy.lesson@N`) | P2/P3 |
| 5 | MCP-мост для диктовки (модуль 5) | Не запрос к Loqum — явная фиксация: это Edufy/AgenTools-компонент (§3), не ожидание от Loqum | M5 | — (вне LOQUM-DEV по дизайну) |
| 6 | Публичная поверхность `@loqum/sdk` (сегодня пустой skeleton) | Низкий (не раньше нужен) | M4/M5 host-фронтенд | P2.4 |

### 5. Риски/пины таймлайна

- **Внешний гейт P0.6** (запрос #2) — критический путь: без реальных
  STT/LLM/TTS ни репетитор (§1), ни диктовка (§2) не становятся продуктом,
  только PoC-транспортом. `[зависит от Loqum P0.6]`.
- **Профиль STT-only** (запрос #1) — операционный риск для M5: диктовка
  контрактно реализуема сегодня, но не обкатана Loqum-стороной.
  `[зависит от Loqum P2/P3]`.
- **Запись/экспорт** (запрос #3) — блокирует M6 (AI-выжимка занятия), не
  блокирует §1/§2 напрямую. `[зависит от Loqum P3]`.
- **Пин фреймворка** `livekit-agents==1.6.4` — апгрейд только через
  контрактные тесты на 4 шва; риск breaking 2.0. Не блокирует Edufy-контракты,
  но операционный риск для Loqum внутренне.
- **`@loqum/sdk` пуст** — не пинить конкретную SDK-поверхность в EDUFY-планах
  до Loqum P2.4; опираться на HTTP/event-контракт напрямую, если понадобится
  раньше.
- **Escape hatch Loqum** (переход на собственный оркестратор поверх LiveKit
  `rtc` SDK, ADR-017, если PoC-гейты провалятся) — не влияет на Edufy-контракты
  (host-payload/event-протокол независимы от внутренней реализации Loqum).

### 6. Открытые вопросы (voice loop)

1. Точный SLA появления реальных провайдеров (запрос #2, P0.6) — вне контроля
   программы EDUFY; адресат — план LOQUM-DEV/владелец Loqum.
2. Явный ADR/профиль «STT-only» на стороне Loqum (запрос #1) — Edufy не может
   его написать за Loqum; фиксируется как запрос.
3. Момент, когда `@loqum/sdk` (P2.4) станет пригоден для host-фронтенда Edufy
   — влияет на выбор транспорта (HTTP/event-контракт напрямую vs SDK).
4. Голос вне репетиторства (опционально) — не в исходном видении модулей 1–3/
   6–8; если появится — контракт переиспользуется без изменений платформы,
   не требует пересмотра этого дока.

Противоречий фундаменту не найдено. Схемных дельт нет — `external_session_id`
уже влит в v2 (DP-06 D-1, консолидировано P4.1).

---

## AI Data Contract

> Источник: `plans/EDUFY/10_design/10_AI_DATA_CONTRACT.md` (P5.4, D22). Проверяет достаточность AI-домена схемы v2 (заморожена, P4 терминальна) под 8 сценариев «Реестр агентов» и каталог tools «Агентный слой»; специфицирует контракт сборки контекста агента, использование pgvector, версионирование модели/промпта для аудита, место хранения eval-данных (согласовано с [[Eval_Design]]).

### 0. Политика

Дефолт — НУЛЕВАЯ схемная дельта; дельта вводится ТОЛЬКО если сценарий
физически не размещается в v2, и тогда строго additive-nullable (D3) с
маркером `(P5 D-x)` + запись в Decision Log + флаг на финальный аудит фазы.
Приватность контекста — только subject-scope (Security_Design §Роли и доступ
v2), не «весь класс/школа» без обоснования. Версионирование — reuse
`ai_tasks.input`/`model`, новой таблицы нет по умолчанию. Eval-хранилище —
одно решение, согласовано с [[Eval_Design]] (не два разных).

### 1. Инвентаризация AI-данных v2 и вердикт достаточности по сценарию

| Таблица | Роль | Статус в v2 |
|:--|:--|:--|
| `ai_agents` | реестр агентов (autonomy/credit_price/config) | as-is-расширение, не тронута |
| `ai_tasks` | единый журнал (FSM, аудит, биллинг, eval-сигнал) | as-is-расширение + `external_session_id`, `ai_task_id`-обратная связь у `ai_crisis_events` |
| `ai_lesson_summaries` | выжимки занятий | новая, `visibility_status` + `ai.summary_publication` |
| `ai_recommendations` | платные рекомендации | новая, `evidence jsonb` |
| `ai_crisis_events` | кризис-детекция (review-контур) | as-is + 3 консолидированные дельты |
| `ai_sessions` / `ai_vlm_results` | as-is репетиторский контур (`tutor`, M7) | без изменений — параллельный контур, слияние с `ai_tasks` вне скоупа |
| `tch_reports` | отчёты учителя (диктовка) | новая, `raw_transcript`/`content_json`/`content_text` |
| `idt_knowledge_map` | mastery по темам (as-is) | без изменений |
| `lib_embeddings` | pgvector 1536 HNSW (as-is, опора M7) | без изменений |

**Вердикт по каждому из 8 сценариев:**

1. **`homework_check`** — контекст: `jrn_submissions.content_text/answers` +
   файлы сдачи (`att_files` morphs) + определение задания `lsn_assignments`
   (as-is) + шкала/категория (через `class_subject_id`). Вывод пишется в
   существующие поля `jrn_submissions.ai_feedback/ai_suggested_value/
   ai_confidence` (уже в v2). **Достаточно.**
2. **`lesson_summary`** — контекст: `jrn_class_sessions.topic` + `jrn_marks`/
   `jrn_attendance`/`jrn_behavior_notes` по `class_session_id` за урок.
   Вывод — `ai_lesson_summaries.summary/highlights/concerns`. **Достаточно.**
3. **`report_dictation`** — контекст: транскрипт Loqum-сессии (не в PG —
   передаётся runtime через `ai_tasks.input`, корреляция `external_session_
   id`). Вывод — `tch_reports.raw_transcript/content_json/content_text` ИЛИ
   маршрутизация в `jrn_behavior_notes`/`soc_posts`. **Достаточно.**
4. **`recommendations`** — контекст: `evidence jsonb` (ссылки на
   `knowledge_map`/`marks`/`attendance`/`summaries`) — структурные ссылки,
   НЕ векторный поиск. **Достаточно** (детали — §3).
5. **`moderation`** — контекст: содержимое `msg_messages`/`soc_posts`
   (пре-скрин) + `mod_reports` (санкции). **Достаточно.**
6. **`crisis`** — контекст: полиморфный источник `source_type/source_id` —
   текст сообщения/поста ИЛИ репетиторская VLM/диалоговая сессия (as-is,
   вне `ai_tasks`). **Достаточно.**
7. **`tutor`** — as-is `ai_sessions`/`ai_vlm_results`, схема не трогается
   (параллельный контур). **Достаточно** (вне скоупа AI Data Contract).
8. **`school_copilot`** — Q&A-контекст: read-model `jrn_school_analytics_
   daily` — уже спроектированная агрегированная витрина директора/админа.
   Draft-write — `soc_posts` (as-is + дельты). **Достаточно.** Черновики
   «приказов» НЕ имеют целевой таблицы в v2 — зафиксировано как пробел, не
   переоткрывается здесь.

**Общий вывод: Must/Should-сценарии полностью размещаются в схеме v2 без
дельты.** Ни один из 8 агентов не требует новой таблицы/колонки для контекста
или вывода.

### 2. Контракт сборки контекста агента

| Сценарий (агент) | Источники контекста → `ai_tasks.input` | Приватность-scope |
|:--|:--|:--|
| `homework_check` | `jrn_submissions{content_text,answers}` + `att_files` (сдача) + `lsn_assignments` (задание) + `jrn_grade_scales/categories` (рубрика) | subject = конкретная `jrn_submissions` строка → student_id её автора; учитель класса/предмета (не вся школа) |
| `lesson_summary` | `jrn_class_sessions.topic` + `jrn_marks`/`jrn_attendance`/`jrn_behavior_notes` WHERE `class_session_id=X` | subject = `class_session_id` → все ученики класса на этом уроке; `audience`-поле фильтрует получателя на выдаче, не на сборке |
| `report_dictation` | Loqum-транскрипт (runtime, НЕ хранится отдельно от `ai_tasks.input`) + контекст автора (`author_id`, `class_id`/`class_subject_id` для intent-роутинга) | subject = учитель-диктующий + целевой класс/ученик после intent-роутинга |
| `recommendations` | `idt_knowledge_map` (mastery по темам, WHERE `student_id=X`) + `jrn_marks`/`jrn_attendance` WHERE `student_id=X` + `ai_lesson_summaries` WHERE `student_id=X` | subject = один `student_id` — строго персональный контекст, НЕ агрегат по классу |
| `moderation` | тело `msg_messages`/`soc_posts` (единичное сообщение/пост, не история переписки целиком, если явно не требуется контекстом угрозы) | subject = конкретное сообщение/пост + его непосредственный тред |
| `crisis` | полиморфный `source_type/source_id` (сообщение/пост/VLM-сигнал) — единичный источник, НЕ агрегация по ученику за период | subject = единичное событие; получатели алерта — роли, не поток контекста |
| `tutor` | as-is: `ai_sessions`/`ai_vlm_results` контекст текущей сессии (голос+VLM), не через `ai_tasks.input` — отдельный контур | subject = текущая сессия ученика (as-is consent-gate) |
| `school_copilot` (Q&A) | `jrn_school_analytics_daily` (read-model, агрегат по школе/классу — ЕДИНСТВЕННЫЙ агент, читающий агрегированный, не персональный, контекст по дизайну роли) | subject = школа/класс директора-инициатора (AzGuard school-контекст) |
| `school_copilot` (draft-write) | то же + шаблон домена-цели (`soc_posts` категория `official`) | subject = школа инициатора; публикация — обычный `soc_posts`-модерационный путь |

**Правило сборки:** доменный сервис формирует `ai_tasks.input` ДО передачи
агенту — JSON-конверт с явными ключами источников (не сырой SQL-дамп).
Приватность энфорсится на этапе СБОРКИ (сервис не кладёт в `input` данные вне
subject-scope), не на этапе чтения агентом — агент не имеет собственного
доступа к БД помимо переданного `input`. `school_copilot` (Q&A) —
единственное осознанное исключение из «строго subject-scope = один
student/session»: его subject по природе роли — агрегированный read-model
школы/класса директора.

### 3. Использование pgvector / embeddings

**`tutor` (as-is, M7):** `lib_embeddings` (1536, HNSW) — существующая опора
репетиторского контура. Не трогается, не расширяется этим item'ом.

**`recommendations`:** **вердикт — векторный поиск/per-student embedding НЕ
требуется по умолчанию.** `ai_recommendations.evidence jsonb` уже
специфицирован фундаментом как ссылки на структурные данные (`knowledge_map`/
`marks`/`attendance`/`summaries`) — mastery-статистика `idt_knowledge_map`
даёт достаточный сигнал без семантического поиска по тексту. Если в будущем
понадобится «подобрать похожий учебный материал под слабую тему»
(content-matching) — `lib_embeddings` уже pgvector-ready и присоединим по
`topic`/`discipline_id` БЕЗ новой инфраструктуры; это гипотетическое
расширение, не текущий сценарий — не вводится как дельта (YAGNI).

**Итог:** embeddings в v2 остаются единственным потребителем — репетиторский
контур M7 (as-is, неизменный). Ни один из 8 `ai_tasks`-агентов не требует
нового pgvector-поля/таблицы.

### 4. Версионирование модели/промпта для аудита

**Решение: reuse `ai_tasks.input`(jsonb) + `ai_tasks.model`(str) при dispatch,
БЕЗ новой таблицы.** Контракт снапшота (обязателен для сервиса dispatch):

- `ai_tasks.model` — точная версия модели на момент запуска (напр.
  `claude-fable-5-20260615`), НЕ ссылка на «текущую» конфигурацию агента —
  пин, а не foreign key на изменяемое состояние.
- `ai_tasks.input` содержит вложенный объект снапшота конфигурации:
  `{prompt_ref: str, prompt_version: str, agent_config_snapshot: {...копия
  ai_agents.config на момент dispatch...}, source_refs: {...источники §2...}}`
  — копия, не ссылка на `ai_agents.config` (которое может измениться после
  запуска и исказить постфактум-аудит).
- Модель/промпт результата (`ai_tasks.output`) неявно версионированы через
  `finished_at`+`model` строки — историческая цепочка `ai_tasks` уже
  append-only по своей природе (новая строка на retry), поэтому «версия N
  промпта дала результат X» восстановима без отдельной таблицы версий.

**Вердикт достаточности для юридической защитимости:** `ai_tasks` уже
покрывает требование «кто/что решило» (вход/выход/статус/подтверждение/
токены/кредиты); добавление снапшота конфигурации в `input` (соглашение
сервиса, не схемная дельта) закрывает последний пробел («какая ИМЕННО
версия промпта/конфигурации использовалась») без новой сущности. Это
соглашение уровня сервиса dispatch — реализация должна гарантировать
заполнение `agent_config_snapshot` на каждый `ai_tasks`-insert.

### 5. Место хранения eval-данных (согласовано с [[Eval_Design]])

**Решение: offline harness (фикстуры), НЕ прод-таблица** — единое решение,
потребляется [[Eval_Design]] без пересмотра:

- **Eval-корпус** (курируемые кейсы для regression-suite по порогам качества)
  живёт как offline-фикстуры (JSON/YAML, курируется вручную из
  анонимизированных реальных `ai_tasks` + синтетических кейсов) — метод
  `architect:eval-design`, ВНЕ прод-схемы Edufy. Обоснование: eval-корпус —
  артефакт CI/QA-процесса разработки, не runtime-данные школы; хранение в
  прод-БД создало бы приватность-риск без операционной пользы.
- **Сигналы деградации в проде** (confirm-rate/override-rate/reject-rate —
  [[Eval_Design]] «Аудит качества агентов») вычисляются КАК ЗАПРОС ПОВЕРХ
  существующего `ai_tasks` (агрегация по `agent_code`/`status`/сравнению
  `output` vs финального доменного значения), НЕ хранятся в отдельной
  eval-таблице. Никакой новой сущности «eval_results»/«agent_metrics» не
  вводится.
- Это одно решение (не два расходящихся): и курируемый регрешн-корпус, и
  runtime-мониторинг качества опираются на `ai_tasks` как единственный
  источник реальных данных — фикстуры лишь ДОПОЛНЯЮТ его синтетикой там, где
  реальных прецедентов недостаточно.

### 6. Дельты

**Дельт нет — reuse доказан.** Все 8 сценариев размещаются в схеме v2 без
новых таблиц/колонок (§1); контекст собирается из существующих полей (§2);
embeddings не требуют расширения (§3); версионирование покрыто существующими
`ai_tasks.input`/`model` при соглашении сервиса dispatch (§4); eval-хранилище
— offline, вне схемы (§5). `Database_Schema (Edufy)` НЕ тронут этим item'ом.

### 7. Открытые вопросы (data contract)

1. Слияние двух AI-контуров (`ai_sessions`/`ai_vlm_results` репетиторства и
   `ai_tasks` фундамента) — явно НЕ решается здесь; если/когда произойдёт,
   `tutor` войдёт в контракт контекста §2 наравне с остальными 7 агентами.
2. Контент-matching через `lib_embeddings` для `recommendations` («подобрать
   похожий материал под слабую тему») — гипотетическое расширение, не входит
   в текущий сценарий; адресат — реализация/будущий пилотный фидбек.
3. `agent_config_snapshot` (§4) — соглашение сервиса dispatch, не enforced на
   уровне схемы (jsonb, не отдельные колонки) — риск: реализация может забыть
   заполнить снапшот, деградировав аудит до текущего поведения (`model`-строка
   без версии промпта); адресат — реализация.
4. Приватность-детализация `moderation` (§2: «не вся история переписки
   целиком») — точный порог «сколько предыдущих сообщений треда передавать
   агенту» не специфицирован числом; адресат — реализация/[[Eval_Design]].
5. `school_copilot` черновики «приказов» — пробел зафиксирован повторно: нет
   целевой таблицы, не вводится здесь как дельта.
