---
tags: [edufy, design, ai-agents, agentools, mcp]
created: 2026-07-08
status: draft
moved-from: plans/EDUFY-2/root/10_design/08_AI_AGENT_LAYER.md
---

# 08 — Архитектура agent/tools: AgenTools/MCP, подтверждение (D4)

> Item плана: P5.2 (D22). Авторинг: Fable 5, 2026-07-08. Проектирует слой
> «доменные tools Edufy ↔ AgenTools-контракты ↔ `ai_tasks`-журнал» поверх
> реестра `07_AI_AGENTS_REGISTRY.md` (P5.1). Формализует D4-сверку (план EDUFY):
> Edufy не заводит третий agent-runtime, а потребляет контракты AgenTools —
> **сейчас** как язык/маппинг (contract-target), **позже** как готовый PHP SDK
> (после AgenTools P2).

## 0. Источники и D4-сверка (актуальный статус AgenTools P0)

**Источники:** `05-Projects/03-Packages/AgenTools/plans/AGENTOOLS/00_MASTER_PLAN.md` §3 (главный вывод —
protocol-first гибрид), §4 (D1–D14), §5.1 (слои); `10_design/domains/
DP-06_ai-agents.md` §0 (AgenTools-сверка) + §2.1–§2.4 (FSM/sequence/таблица
статус×side-effects); `10_design/04_ACCESS_MODEL.md` §5 (агент-субъект,
capability vs runtime-scope); `10_design/01_CONCEPT.md` §5 (правило confirm) +
§9 («не заводим третий agent-runtime»); `20_research/A-03_loqum-contract.md`
§2 (tool calling → MCP, «план, не код»); `10_design/07_AI_AGENTS_REGISTRY.md`
(выход P5.1 — источник списка агентов/автономии для §3).

**Проверка актуального статуса AgenTools P0 (обязательна перед exec, ТЗ п.
Required Reads):**

```
$ ls 05-Projects/03-Packages/AgenTools/plans/AGENTOOLS/phases/
P0.md P1.md P2.md P3.md P4.md P5.md
$ head -4 05-Projects/03-Packages/AgenTools/plans/AGENTOOLS/handoff.md
# HANDOFF — 2026-07-07 — after P0.1
Next: /task:plan-exec AGENTOOLS P0.2
Done: P0.1 закрыт — приватный git-репозиторий создан, скелет структуры
(spec/fixtures/conformance/php/dart/tools), spec_lint.py, первый коммит.
```

Статус: **только P0.1 закрыт** (репозиторий-скелет + линтер, НЕ контент спеки).
P0.2–P0.11 (research-пины библиотек, **6 нормативных доков** D6 — Action
Lifecycle/Confirmation Protocol/Scenario Schema/Audit Event Schema/Idempotency
Model + overview, fixtures, кросс-ревью, vault-синк) — ещё не начаты.
Подтверждает допущение D22 плана EDUFY: «AgenTools P0 не начат» — верно и на
момент exec P5.2. Пять документов D6 существуют сегодня только как раздел
§5–§6 `00_MASTER_PLAN.md` (дизайн-набросок, не финализированная спека с JSON
Schema/fixtures). Этот item опирается на `00_MASTER_PLAN.md` §5–§6 как на
**наиболее авторитетный текущий источник контракта** — при расхождении с
будущей формальной спекой (после P0.2–P0.11 AgenTools) переоткрытие
неизбежно, зафиксировано как риск §7.

**D4-сверка (вывод):** конвергенция подтверждена на уровне НАМЕРЕНИЯ, не кода.
`ai_tasks` (DP-06) и AgenTools Confirmation Protocol (D6②) уже описывают одну и
ту же машину (two-phase prepare→preview→commit); `ai_tasks.confirm_required`
и D7 side-effect model (`read|draft|write|irreversible` ×
`none|confirm|double_confirm`) — совместимые словари, не идентичные термины.
Edufy НЕ ждёт AgenTools P0 для проектирования домена (схема v2 заморожена,
P4 терминальна) — реализует контракты СВОИМ кодом уже сейчас (см. §5), с
явной точкой замены на PHP SDK, когда он появится (AgenTools P2).

**Архитектурная развилка, не покрытая напрямую AGENTOOLS-планом (важно для
§5):** AgenTools §5.5 разграничивает реализацию контрактов между `corex/ai`
(PHP, Flex-контур) и `axioma_*` (Dart, Axioma-контур) — **Edufy НЕ входит ни в
один из двух контуров**: репо `~/projects/edufy` — самостоятельное Laravel
13.8-приложение с AzGuard, НЕ построено на CoreX (в отличие от FlexCRM) и не
Dart/Axioma. Edufy — **третий потребитель** PHP SDK AgenTools, не через
`corex/ai`, а напрямую (composer-зависимость на будущий приватный AgenTools
PHP-пакет). Это не противоречит D8 AGENTOOLS («AgentKit не заменяет corex/ai и
axioma_assistant — они его реализуют») — Edufy реализует контракты
самостоятельно, тем же способом, каким это делает `corex/ai`, но без
посредника. Зафиксировано явно, чтобы реализация не молчаливо предполагала
наличие `corex/ai` в Edufy (его там нет).

## 1. Слои

```mermaid
flowchart TB
  subgraph EDUFY["Edufy (Laravel 13.8, PHP 8.3, AzGuard) — домен"]
    DT["Доменные tools Edufy<br/>(§4: journal.grade_homework, reports.dictate,<br/>moderation.*, social.draft_news, recommendations.generate,<br/>lessons.summarize, crisis.alert, copilot.query)"]
    AD["Тонкий внутренний адаптер контрактов<br/>(§5 — временный, до AgenTools P2)"]
    AT["`ai_tasks` — единый журнал<br/>(FSM + audit + credits, DP-06)"]
    AZ["AzGuard — capability-гранты панели `api`<br/>(ACCESS_MODEL §5)"]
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
  V["Голос: Loqum (P5.3)"] -.текст.-> DT
```

Читать: сегодня доменные tools Edufy пишут прямо в `ai_tasks` и проверяются
AzGuard-грантами БЕЗ участия AgenTools-кода — тонкий адаптер существует только
как **словарь понятий** (side-effect-алиасы D7, лексика Confirmation
Protocol), не как исполняемая зависимость. Когда AgenTools P2 выпустит PHP
SDK, адаптер заменяется на реальную composer-зависимость без изменения формы
доменных tools (см. §5 построчно).

## 2. Маппинг FSM `ai_tasks` ↔ AgenTools Action Lifecycle / Confirmation Protocol

AgenTools Action Lifecycle (`00_MASTER_PLAN.md` §5.2): `CREATED → RUNNING →
WAITING_INPUT (elicitation) | WAITING_APPROVAL (preview) | EXECUTING_TOOL →
COMPLETED | FAILED_RETRYABLE | FAILED_TERMINAL | CANCELLED | EXPIRED`.
Confirmation Protocol (§5.3): `prepare(args)→preview→accept|decline|edit→
commit(token)`.

| `ai_tasks.status` (DP-06 §2.1) | AgenTools Lifecycle-эквивалент | Confirmation Protocol-фаза | Примечание |
|:--|:--|:--|:--|
| `queued` | `CREATED` | — (до `prepare`) | сервис создал task, воркер ещё не забрал |
| `running` | `RUNNING` | `prepare(args)` выполняется | LLM/агент-вызов; на выходе — preview payload |
| `awaiting_confirmation` | `WAITING_APPROVAL` | `preview` показан, ждёт `accept\|decline\|edit` | `ai_tasks.output` = preview payload; `confirmation_token`-эквивалент — сам `ai_tasks.id` + `status` (нет отдельного токена — Edufy проще: сессия УЖЕ идентифицирована id, TTL не нужен, т.к. инв. 43 сознательно НЕ auto-expire `awaiting_confirmation`) |
| `confirmed` | `EXECUTING_TOOL` | `commit(token)` начат | домен-INSERT исполняется в этом переходе (DP-06 §2.4) |
| `completed` | `COMPLETED` | `commit` завершён | домен-действие durable + credits списаны |
| `rejected` | *(нет прямого эквивалента — см. ниже)* | `decline` | человек отклонил preview целиком |
| `failed` | `FAILED_RETRYABLE` (семантически) / трактуется как `FAILED_TERMINAL` для конкретной строки | — | Edufy НЕ resume той же строки (DP-06 §1 сц. 6: retry = НОВЫЙ `ai_tasks`), поэтому конкретная запись терминальна как `FAILED_TERMINAL`, а «retryable» реализуется на уровне сервиса (новый task), не на уровне FSM-строки |
| `cancelled` | `CANCELLED` | — | subject отозван (инв. 44) |
| *(нет)* | `WAITING_INPUT` (elicitation) | — | Edufy сознательно НЕ использует — `ai_tasks` не моделирует многоходовый диалог с доуточнениями (DP-06 §2.1, «зона будущего Scenario Runner, ещё не спроектирован»); ephemeral-уточнения `school_copilot` живут в UI-чате вне `ai_tasks` |
| *(нет)* | `EXPIRED` | — | Edufy сознательно НЕ использует — DP-06 §2.1 разводит оба кандидатных случая иначе (`timeout` sweep → `failed`; долгий `awaiting_confirmation` — корректное бизнес-состояние, не auto-expire) |

**Расхождение, зафиксированное явно (не решается здесь, не блокер):**
AgenTools Lifecycle не содержит состояния, эквивалентного `rejected`
(человек сознательно отклонил preview, отличное от `cancelled` — subject
отозван доменной стороной). У AgenTools `decline` в Confirmation Protocol
описан как действие внутри `WAITING_APPROVAL`, но целевое терминальное
состояние после `decline` в §5.2 не перечислено отдельно (вероятно
сворачивается в `CANCELLED`). Edufy сохраняет собственное разграничение
`rejected` vs `cancelled` (разные причины, разная семантика в
`jrn_submissions`/DP-03) — это **вход для будущей спеки AgenTools**
(кандидат: явное `DECLINED`-состояние), не расхождение, которое Edufy обязан
устранять сегодня. Флаг — §7 открытый вопрос.

**Расхождение durable/retry-модели (зафиксировано, совместимо):** AgenTools
D10 предполагает checkpoint-resume той же сессии; Edufy (DP-06 §1 сц. 6)
осознанно проще — retry создаёт НОВУЮ строку `ai_tasks`, не резюмирует старую.
Совместимо, т.к. D10 — деталь SDK-реализации («внутренняя деталь corex, не
требование спеки»), не обязательное поведение потребителя контракта.

## 3. Таблица side-effect × confirmation (8 агентов, алиасы на D7)

D7 (`00_MASTER_PLAN.md`): `side_effect: read|draft|write|irreversible` ×
`confirmation: none|confirm|double_confirm`. У Edufy сегодня **irreversible
нет** (зафиксировано явно, не гипотетически).

| Агент (P5.1) | Действие | `side_effect` (D7) | `confirmation` (D7) | Алиас `ai_tasks` | Автономия (P5.1 реестр) |
|:--|:--|:--|:--|:--|:--|
| `homework_check` | запись оценки в `jrn_marks` | write | confirm | `confirm_required=true` | confirm (hard-floor) |
| `lesson_summary` | генерация резюме в `ai_lesson_summaries` (draft) | draft | none (мягкий гейт `visibility_status`, не `ai_tasks`-confirm) | `confirm_required=false` | auto (configurable-кандидат) |
| `report_dictation` | структурирование + раскладка по целевой таблице | write | confirm (two-phase) | `confirm_required=true` | confirm (hard-floor) |
| `recommendations` | генерация в `ai_recommendations` (draft, premium-gate на публикации) | draft | none (гейт — entitlement при публикации, не `ai_tasks`-confirm) | `confirm_required=false` | auto (configurable-кандидат) |
| `moderation` — hide | скрытие контента при высоком риске (`moderation_status`) | draft (обратимо, техническое действие) | none | `confirm_required=false` | auto (hard-floor) |
| `moderation` — sanction | санкция в `mod_reports` | write | confirm | `confirm_required=true` | confirm (hard-floor) |
| `crisis` | запись `ai_crisis_events` + auto-алерт человеку | write *(исключение из общего правила — см. ниже)* | **none** (fail-open, инв. 39) | `confirm_required=false`, никогда `awaiting_confirmation` | auto-alert (hard-floor, консервативнее общей D7-логики) |
| `tutor` | hint-подсказки | read (assist) | none | *(вне `ai_tasks`-lifecycle — DP-06 §0 находка, параллельный контур)* | auto/consent-gate (hard-floor, вне периметра этой таблицы) |
| `school_copilot` — Q&A | чтение + ответ, без домен-записи | read | none | `confirm_required=false`, прямой `running→completed` | assist |
| `school_copilot` — draft-write | черновик новости в `soc_posts` (`author_id=NULL`) | draft *(классифицируется как draft, не write — публикация всё равно проходит обычный `soc_posts`-модерационный путь, не отдельный `ai_tasks`-confirm поверх)* | confirm *(на уровне `ai_tasks` — да, т.к. `confirm_required=true` в реестре P5.1)* | `confirm_required=true` | confirm |

**Исключение `crisis` из общего правила D7 (зафиксировано явно, не
переоткрывается):** обычная логика D7 «выше риск → строже гейт» дала бы
`irreversible`/`double_confirm` для события такой важности. Фундамент
(P5.1 §3, инв. 39) сознательно инвертирует: `crisis` — единственный агент,
где **строгость реализуется через отсутствие гейта** (задержка ради
подтверждения сама создаёт риск, R-03 Forbes/Character.AI). AgenTools D7
таблица не предусматривает этот кейс explicitly — Edufy трактует `crisis` как
side-effect `write` с `confirmation=none` при исполнении, что формально легально
в словаре D7 (write допускает `none` в теории), но семантически является
осознанным platform-override, а не дефолтным выбором «write ⇒ confirm».
Зафиксировано как кандидат-уточнение спеки AgenTools (§7).

**Проверка «нет irreversible» (обязательный вывод item'а):** ни одно
доменное действие Edufy сегодня не является физически необратимым в
терминах D7 (даже санкция модерации/оценка — редактируемы человеком постфактум
через существующие домен-механизмы правки, DP-03/DP-04); `irreversible/
double_confirm` в каталоге §4 не используется.

## 4. Каталог доменных tools Edufy

По одному tool на write/draft-эффект агента (Implementation Rules), имя
`<домен>.<действие>`. Q&A-режим `school_copilot` включён как единственный
чисто `read`-tool (не требует ai_tasks-confirm, но существует как вызываемый
контракт).

| Tool | Агент | `side_effect` | Capability-грант (панель `api`, ACCESS_MODEL §5) | Целевая таблица |
|:--|:--|:--|:--|:--|
| `journal.grade_homework` | `homework_check` | write/confirm | `api.journal.submissions.ai_review` *(пример из ACCESS_MODEL §5, уже зафиксирован)* | `jrn_submissions` → `jrn_marks` |
| `lessons.summarize` | `lesson_summary` | draft/none | `api.lessons.summaries.ai_generate` *(новый слаг, предложен этим item'ом)* | `ai_lesson_summaries` |
| `reports.dictate` | `report_dictation` | write/confirm (two-phase) | `api.reports.dictate` *(пример из ACCESS_MODEL §5)* | `tch_reports` / `jrn_behavior_notes` / `soc_posts` (routed) |
| `recommendations.generate` | `recommendations` | draft/none | `api.recommendations.ai_generate` *(новый слаг)* | `ai_recommendations` |
| `moderation.prescreen` | `moderation` (hide) | draft/none | `api.moderation.prescreen` *(новый слаг)* | `msg_messages`/`soc_posts`.`moderation_status` |
| `moderation.apply_sanction` | `moderation` (sanction) | write/confirm | `api.moderation.sanction` *(новый слаг)* | `mod_reports` |
| `crisis.alert` | `crisis` | write/none (исключение §3) | `api.crisis.alert` *(новый слаг — read-only детекция + insert-only событие, не доменное «действие над ребёнком» — ACCESS_MODEL §5 трактовка)* | `ai_crisis_events` |
| `social.draft_news` | `school_copilot` (draft-write) | draft/confirm | `api.social.posts.ai_draft` *(новый слаг)* | `soc_posts` |
| `copilot.query` | `school_copilot` (Q&A) | read/none | `api.copilot.query` *(новый слаг)* | нет (ephemeral, не пишет домен) |

`tutor` — вне каталога (DP-06 §0: параллельный as-is контур `ai_sessions`,
слияние с `ai_tasks`/tools-моделью не в скоупе P5, не переоткрывается).

Все Capability-слаги, кроме двух примеров из ACCESS_MODEL §5 (`api.journal.
submissions.ai_review`, `api.reports.dictate`), **предложены этим item'ом
впервые** — их фактическое создание в AzGuard-конфиге относится к реализации
(планы после P7), не к дизайну; трассировка «агент → грант» здесь фиксирует
контракт, не код.

## 5. D22: contract-target сейчас / SDK-swap позже — построчный фоллбэк

| # | Что | Сейчас (contract-target) | Позже (AgenTools P2+) |
|:-:|:--|:--|:--|
| 1 | Side-effect модель (D7) | Edufy классифицирует свои 9 tools по словарю `read/draft/write/irreversible` × `none/confirm/double_confirm` (§3–§4) как ОБЩИЙ ЯЗЫК с будущим SDK — без импорта кода AgenTools | PHP SDK предоставит типизированные enum/валидаторы вместо ручной таблицы §3 |
| 2 | Confirmation Protocol (two-phase) | Реализовано СВОИМ кодом через `ai_tasks` FSM (DP-06 §2.2/§2.3 sequence) — `awaiting_confirmation`≈preview, `confirm`≈commit; нет `confirmation_token`/TTL — не нужны, пока `ai_tasks.id`+`status` их заменяют | PHP SDK даст готовый `prepare/preview/commit`-контракт с токеном/TTL — Edufy МОЖЕТ мигрировать (не обязана, если текущая модель работает; миграция — отдельное решение реализации) |
| 3 | Action Lifecycle FSM | `ai_tasks.status` (8 значений, DP-06 §2.1) — самостоятельная, уже верифицированная FSM; §2 этого дока — только МАППИНГ для сверки словаря, не замена | AgenTools Lifecycle остаётся референсом; полный переход на чужую FSM не планируется (не обязателен D8: «SDK реализуют контракты», Edufy уже реализует эквивалент своим кодом) |
| 4 | MCP wire-протокол (D3) | НЕ используется — сегодня нет внешнего MCP-клиента, вызывающего Edufy-tools по сети; LLM-вызовы идут напрямую из доменного PHP-кода к провайдеру (аналог D5 AGENTOOLS: «напрямую через нативные шлюзы, не через MCP sampling») | Когда потребуется межпродуктовый доступ (напр. school_copilot дергается из другого продукта экосистемы) — обернуть каталог §4 в реальный MCP-сервер поверх PHP SDK; сегодня нет такого потребителя, реализация преждевременна (YAGNI) |
| 5 | Scenario Schema (многошаговые цепочки) | НЕ используется — все 9 tools §4 однооперационны (LLM-шаг → опциональный confirm → domain-write), нет декларативных цепочек `extract→clarify→save` уровня FlexCRM `crm.daily_report@1` | Если появится многошаговый сценарий (напр. диктовка с доуточнением полей) — либо `ai_tasks` расширяется процессно (не схемно), либо ждать Scenario Runner SDK; сегодня не требуется (`report_dictation` — одна LLM-операция, не цепочка) |
| 6 | Elicitation (уточняющие вопросы) | НЕ используется на уровне `ai_tasks` (DP-06 §2.1 вердикт) — ephemeral-уточнения `school_copilot` живут в UI-чате | AgenTools D4 (MCP elicitation form-mode) — кандидат для будущего Scenario Runner, вне скоупа текущих 9 tools |
| 7 | Реализующий контур | Edufy — самостоятельный Laravel-код (не `corex/ai`, не `axioma_*`, см. §0) — тонкий внутренний адаптер = ЭТОТ документ + существующий доменный код `ai_tasks`-сервиса, БЕЗ отдельного класса-адаптера в коде сегодня (адаптер — архитектурное соглашение, не артефакт) | Прямая composer-зависимость на приватный `agentools/php`-пакет (после AgenTools P2); замена — точечная (доменный сервис начинает вызывать SDK-классы вместо собственных структур `ai_tasks`), не архитектурный слом (FSM/таблицы БД не меняются, это ADR для реализации, не для P5) |
| 8 | Идемпотентность | Реализовано СВОИМ индексом (DP-06 D-3: частичный уникальный `(agent_code, subject_type, subject_id)` на нетерминальные статусы) — уже эквивалент AgenTools Idempotency Model на уровне субъекта, без общего ключа `tenant:session:step:hash(args)` | SDK может предложить более общий idempotency-key формат для многошаговых сценариев — неприменимо, пока нет цепочек (см. п.5) |
| 9 | Audit Event Schema | `ai_tasks` уже покрывает аудит (вход/выход/статус/подтверждение/токены/кредиты, ACCESS_MODEL §5) — своя схема, не формат AgenTools D6④ | Возможна конвертация в формат AgenTools Audit Event Schema, если появится кросс-продуктовый аудит-дашборд экосистемы (спекулятивно, не решается здесь) |

**Итог фоллбэка:** Edufy реализует ПОЛНОЕ покрытие функциональности (FSM +
confirmation + idempotency + audit) собственным кодом уже сегодня, используя
словарь AgenTools (D7 side-effect, Lifecycle-имена) как понятийный МОСТ для
будущей сверки — не как исполняемую зависимость. Ни второй `ToolRegistry`, ни
обход AzGuard-грантов/`ai_tasks`-журнала не вводятся (запрет (а)/(б) ТЗ).

## 6. Агент как субъект доступа per-run

Наследует `ACCESS_MODEL §5` без пересмотра (не переоткрывается здесь), с
проекцией на каталог §4:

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
  принцип на транспортном уровне: MCP-сервер аутентифицирует agent-principal
  один раз (capability), scope резолвится доменным кодом на каждый вызов
  инструмента, а не MCP-сессией (соответствует D3 «stateless-ready», состояние
  — в БД приложения, не в MCP-сессии).
- `jrn_marks` физически недоступен агенту напрямую (нет capability в реестре,
  не «есть, но заблокирован») — `journal.grade_homework` (§4) пишет только
  через `confirm→confirmed`-переход `ai_tasks`, что и есть единственный путь.

## 7. Открытые вопросы

1. Расхождение FSM `rejected` vs AgenTools `decline`/`CANCELLED` (§2) — не
   решается здесь (Edufy не правит чужую спеку); кандидат-уточнение для
   AgenTools P0.2–P0.11 при написании нормативного Action Lifecycle-документа
   — зафиксировать как feedback, не блокер EDUFY.
2. Классификация `crisis` как write/none-исключение из D7 (§3) — то же самое:
   валидный локальный выбор Edufy, потенциальный вход для уточнения таблицы D7
   AgenTools (её текущая форма в §5.4 плана AGENTOOLS не разбирает
   safety-override кейсы явно).
3. Момент и решение о реальной MCP-обёртке каталога §4 (когда появится внешний
   потребитель — другой продукт экосистемы или сторонний LLM-клиент) — не
   продуктовый вопрос P5, а вопрос реализации/roadmap → **P7**.
4. Точное будущее имя/API PHP SDK-классов, которые заменят тонкий адаптер
   (строка 7 §5) — зависит от AgenTools P2 (не начат), не решается здесь.
5. `school_copilot` черновики «приказов» (упомянуты в CONCEPT §5 наравне с
   «новостями») — сегодня в схеме v2 есть только `soc_posts.ai_task_id` как
   целевая таблица AI-черновика (§4 `social.draft_news`); отдельной таблицы
   «приказов» в 02_DATA_MODEL нет — черновик приказа сегодня НЕ имеет
   схемной цели. Не вводится как схемная дельта здесь (вне Scope P5.2, зона
   P5.4/реализация) — зафиксировано как пробел для явного решения там, не
   замалчивается.
