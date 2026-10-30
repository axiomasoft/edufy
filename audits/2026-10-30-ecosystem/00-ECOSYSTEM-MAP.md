# Карта аудитов развития Edufy и экосистемы

Подготовлено 2026-10-30 по диалогу [edufy-next-eco](source/edufy-next-eco.md). Это очищенные входные материалы для будущих проектных планов Opus. Планы, задачи, реализация, merge и публикация в этой работе не выполнялись.

## Итоговые границы

1. **Одна AI-платформа AgenTools. Отдельного Botkit в целевой схеме не будет**; его полезные механизмы и тесты переносятся в AgenTools. Assistant Runtime и Actions сохраняют внутренние границы.
2. **Edufy AiCore сохраняется**: образовательные сессии, педагогика, subject/lesson/learner providers, согласованная host policy, принятие knowledge observations, handoff и адаптеры. Общие механизмы не проектируются заново.
3. **Chatom хранит видимый transcript**, AgenTools — execution/context/summary refs, Loqum — realtime/media/delivery facts. Доменные данные — у существующих владельцев.
4. **Первый model loop центральный в AgenTools.** Edge execution Loqum — возможная поздняя оптимизация после measured latency и ADR/ограниченного lease. У invocation один владелец.
5. **ControLLM = metering, Tariffler = entitlement, Commerce/Billium = деньги.** Наличие таблиц usage/budget в RFC не создаёт вторых платформ этих доменов. Отдельный EvalKit не включён в схему: проверки качества остаются в AgenTools/Edufy.
6. **Закрытие гибридной архитектуры и новая продуктовая программа — разные работы.** Остановка/невыполненный gate текущего Edufy не снимаются подготовкой аудитов.

Это направление следующего проектирования. Прямо подтверждены владельцем объединение под AgenTools, прекращение отдельного Botkit и отсутствие обязательного отдельного EvalKit; остальные предложения требуют сверки и оформления в плане/ADR, а не считаются реализованными.

## Что читать в проектах

| Проект | Аудиты |
|:--|:--|
| Edufy | [Edufy-01-Hybrid-Architecture-Closure-2026-10-30](Edufy-01-Hybrid-Architecture-Closure-2026-10-30.md); [Edufy-02-Conversational-Journeys-2026-10-30](Edufy-02-Conversational-Journeys-2026-10-30.md); [Edufy-03-AI-Profiles-Materials-2026-10-30](Edufy-03-AI-Profiles-Materials-2026-10-30.md); [Edufy-04-Ecosystem-Integration-2026-10-30](Edufy-04-Ecosystem-Integration-2026-10-30.md) |
| AgenTools | [AgenTools-01-Unified-Platform-2026-10-30](../../../packages/agentools/audits/2026-10-30-ecosystem/AgenTools-01-Unified-Platform-2026-10-30.md); [AgenTools-02-Context-Profiles-Knowledge-2026-10-30](../../../packages/agentools/audits/2026-10-30-ecosystem/AgenTools-02-Context-Profiles-Knowledge-2026-10-30.md); [AgenTools-03-Runtime-Recovery-2026-10-30](../../../packages/agentools/audits/2026-10-30-ecosystem/AgenTools-03-Runtime-Recovery-2026-10-30.md); [AgenTools-04-Technical-Reference-2026-10-30](../../../packages/agentools/audits/2026-10-30-ecosystem/AgenTools-04-Technical-Reference-2026-10-30.md); [AgenTools-05-Models-Cache-Operations-2026-10-30](../../../packages/agentools/audits/2026-10-30-ecosystem/AgenTools-05-Models-Cache-Operations-2026-10-30.md) |
| Botkit | [Botkit-Retirement-Migration-2026-10-30](../../../packages/botkit/audits/2026-10-30-ecosystem/Botkit-Retirement-Migration-2026-10-30.md) |
| Loqum | [Loqum-Voice-Runtime-2026-10-30](../../../packages/loqum/audits/2026-10-30-ecosystem/Loqum-Voice-Runtime-2026-10-30.md) |
| Chatom | [Chatom-AI-Transcript-2026-10-30](../../../packages/chatom/audits/2026-10-30-ecosystem/Chatom-AI-Transcript-2026-10-30.md) |
| Vaulter | [Vaulter-Materials-Artifacts-2026-10-30](../../../packages/vaulter/audits/2026-10-30-ecosystem/Vaulter-Materials-Artifacts-2026-10-30.md) |
| SocKit | [SocKit-Edufy-Readiness-2026-10-30](../../../packages/sockit/audits/2026-10-30-ecosystem/SocKit-Edufy-Readiness-2026-10-30.md) |
| Billium | [Billium-Edufy-Budget-Boundary-2026-10-30](../../../packages/billium/audits/2026-10-30-ecosystem/Billium-Edufy-Budget-Boundary-2026-10-30.md) |
| ControLLM | [ControLLM-AI-Usage-2026-10-30](../../../packages/agentools/audits/2026-10-30-ecosystem/related/ControLLM-AI-Usage-2026-10-30.md) |
| Tariffler | [Tariffler-AI-Admission-2026-10-30](../../../packages/agentools/audits/2026-10-30-ecosystem/related/Tariffler-AI-Admission-2026-10-30.md) |
| Проверка качества (AgenTools) | [AgenTools-06-Evaluation-Options-2026-10-30](../../../packages/agentools/audits/2026-10-30-ecosystem/AgenTools-06-Evaluation-Options-2026-10-30.md) |

Для ControLLM и Tariffler локальные кодовые репозитории не найдены: их контрактные требования помещены в related-раздел AgenTools. Отдельный EvalKit не принят владельцем; требования к качеству находятся в AgenTools-06. Новые репозитории и пустые реализации не создаются.

## Противоречия и принятые при раскладке поправки

| В диалоге/старых документах | Как читать теперь |
|:--|:--|
| Общий runtime в AiCore → в Botkit → единый Botkit → AgenTools | Последний вариант и прямое уточнение владельца: AgenTools; предыдущие организационные варианты superseded, полезные механизмы сохранены |
| AgenTools только actions, отдельный Botkit только assistant | Это внутренние обязанности одной платформы, не два самостоятельных AI-продукта |
| AiCore теряет AI execution ownership после переноса generic runtime | Внешняя граница Edufy сохраняется; embedded package реализует механизм. Новые `agt_*` не дублируют текущие tasks/confirmations |
| Ранний `run_id` = каждый LLM-вызов | Финальный RFC: Run обрабатывает Turn, ModelInvocation — один provider call |
| Создать нового Learning owner для knowledge map | Действующие target architecture и AiCore passport: person-level knowledge map у AiCore; перенос без ADR не предлагается |
| Loqum «только аудиотруба» либо самостоятельный второй LLM runtime | LiveKit media orchestration сохраняется; model execution ownership явно один. Первый путь — host/AgenTools loop |
| Loqum «Phase 0 без кода» | Локальные README/offline-preparation показывают Session API/SDK/journal/synthetic runtime; live providers/recording/pilot остаются неподтверждёнными |
| SocKit «репо нет» либо «уже интегрировано» | Локальный pre-1.0 repo есть; host production qualification Edufy и FOUNDATION blocker не закрыты |
| «Отдельного подходящего Agent Tools нет» в требованиях 2026-10-19 | Repo AgenTools есть; совместимость и пригодность для нового интеграционного профиля требуют проверки |
| ControLLM может стать model gateway | По D15/канону только metering; gateway/routing у runtime/adapters |
| Billium автоматически забирает школьные credits и entitlement | Открытый вариант A конфликтует с текущей money boundary; сначала scope decision, текущий Billing остаётся |
| `agentools-evaluation` / отдельный EvalKit обязательны | Не принято владельцем: проверки внутри AgenTools/Edufy, возможное выделение позже по необходимости |
| Новое PHP-only дерево не содержит spec/fixtures/conformance/Dart | Это не разрешение удалить их; сохранить protocol/native/offline obligations и доказать migration compatibility |
| Наличие Composer package / fixtures / README = готовность | Разделять implementation, component, isolated consumer, host E2E, live provider и pilot evidence |
| Весь generated ответ записан как услышанный | Delivered/displayed/synthesized/generated отдельно; interrupted portion и conservative evidence |
| R0…R5 классы эффектов и R0…R6 стадии | Разные классификации; не одно поле или один enum |
| Заморозить все старые планы как completed | Архивировать историю с остаточными обязательствами; FOUNDATION blocked и HYBRID paused не становятся done |
| Выполнить полный gate/CI/merge прямо из отчёта | Это будущие acceptance activities. Действующая остановка и bounded FAST-LANE не отменены |
| `supported/unsupported/unknown/verified` как один capability enum | В RFC смешаны поддержка и степень проверки; финальную схему нормализовать, не считать unknown=true |
| Gemini/Claude/Yandex version/TTL/deprecation statements | Сохранены как [UNVERIFIED] кандидаты/вопросы, не production pins и не проверенные внешние факты |
| «Полный closure prompt находится в отчёте выше» | Отдельного вложения в предоставленном файле нет. Отсутствующий текст не восстанавливался и не объявлялся найденным |

Исходные схемы сведены к финальным границам; package DAG, text/action sequence, voice sequence, profile/context pipeline и book pipeline находятся у владельцев. Старые схемы с Botkit как отдельным блоком сохранены только в архиве исходника.

## Межпроектные результаты, которые должен учесть Opus

| Результат | Ведущий владелец | Что требуется от соседей |
|:--|:--|:--|
| Hybrid baseline | Edufy | Фактические package inventory/pins, без массового cutover |
| Unified assistant/action contracts | AgenTools | Botkit donor inventory; native PHP/Dart compatibility; SDK loop control |
| Durable text golden journey | Edufy + AgenTools | Chatom history/delivery, один relay, permissions, usage/admission |
| Педагогические profiles/materials | Edufy | AgenTools compiler/Knowledge; Files/Vaulter versions; quality harness |
| Social foundation | SocKit + Edufy | prescreen/report/cascade и ModKit boundary; не обязательный transport всего чата |
| Upload/material/artifact lifecycle | Vaulter + Edufy Files | K2/visibility/scan/hold и knowledge invalidation |
| Voice continuity | Loqum + AgenTools + Edufy | Final utterance, one loop, playout receipt, consent и live-provider evidence |
| AI accounting | Host + metering/entitlement/money owners | Один usage contract, no double count, unknown/reservation semantics |
| Quality rollout | Edufy + AgenTools | Task-specific qualifications, source gold, canary/disable/rollback |

Это dependency map, не очередь задач. Реальные планы и статусы создаются позже в workspace Swissknifeman. Подготовка пакетов может идти параллельно закрытию Edufy, но не смешивает два production cutover в одной архитектурной миграции.

## Сохранность и предел проверки

- Исходник: 8 864 строки; SHA-256 `05a4fff4e97b2f33c9db97196ff4bd96757dbbc3ce4bcd786449ce2c50f38c48`. Копия в `source/` неизменна; оригинал Brain не редактировался.
- [Edufy-Ecosystem-Source-Coverage-2026-10-30](99-SOURCE-COVERAGE.md) связывает каждый раздел источника с владельцем/аудитом и явно отмечает superseded/duplicate/context-only. Это навигационное доказательство покрытия, не автоматическое доказательство тождества смысла.
- Полные деревья, все таблицы и PHP/SQL/YAML-примеры финального RFC перенесены в AgenTools Technical Reference. Остальные повторяющиеся требования сведены к одному тематическому аудиту и ссылкам.
- Сверены локальные канон/паспорт/интеграционные требования, README/manifests и текущий workspace Edufy. Это документальная сверка, не построчный аудит всех repos, не новый запуск тестов, не проверка live providers/CI и не внешний market research.
- mAInd `project:brain` недоступен; `maind health --cwd` подтвердил проблему memory daemon. Работа выполнена по документам, среда/настройки памяти не менялись.

Локальные revisions на момент сверки: Edufy `d430cf820c9c`, AgenTools `618c37644ce9`, Botkit `59c701335f31`, Loqum `a249216d854d`, Chatom `e9f7145a6f7f`, SocKit `ad7af9e429e1`, Vaulter `03dce04bbb5f`. Наличие иных незавершённых изменений сохраняется; HEAD не заменяет их содержимое.
