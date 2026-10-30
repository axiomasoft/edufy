---
parent: "[[Edufy]]"
type: index
tags: [edufy, dev]
created: 2026-05-30
---

# 🛠️ 03_Dev — Техническая документация

> [!note] Назначение
> Подробные технические документы для разработчиков и ИИ-агентов.

| Файл | Описание |
|:---|:---|
| [[BRD (Edufy)]] | Бизнес-требования: что делает сервис, F-требования, MVP-объём |
| [[PRD]] | User stories с AC (Given/When/Then), edge cases, RICE-приоритизация |
| [[ADR-001_tech_stack]] | ADR: Laravel 12 монолит + Reverb (закрывает противоречие FastAPI/Laravel) |
| [[ADR-002_ai_strategy]] | ADR: API-first MVP → self-hosted Фаза 2, eval-гейт миграции |
| [[ADR-003_prompt_architecture]] | ADR: промпт-архитектура — VLM + LLM (слоистый) + crisis-классификатор + методики |
| [[ADR-004_mega_portal_architecture]] | ADR: модульный монолит мега-портала (`Modules/<Name>`, DDD-слои) |
| [[ADR-005_hybrid_service_architecture]] | ADR: самостоятельные owner profiles в monorepo, общая PostgreSQL, закрытая композиция и отдельные релизы |
| [ADR-006](ADR/ADR-006_apps_per_service_monorepo.md) | Отдельное Laravel-приложение и Composer-граф на сервис; состав частично заменён ADR-007 |
| [ADR-007](ADR/ADR-007_service_cells_target_architecture.md) | Принятая целевая архитектура: 12 owner-cells + admin BFF, cutover-реестр и отклонения от audits/arch.md |
| [ADR-008](ADR/ADR-008_unified_ai_platform_integration.md) | Спроектированная интеграция AgenTools, AiCore, Chatom и Loqum; реализация и rollout ещё не выполнены |
| [21_AI_ECOSYSTEM_STATE_CONTRACTS.md](design/21_AI_ECOSYSTEM_STATE_CONTRACTS.md) | Состояния, один writer, IDs/envelope, recovery и первый текстовый материал |
| [22_TEXT_TEACHER_JOURNEY.md](design/22_TEXT_TEACHER_JOURNEY.md) | Первый student web/teacher AI сценарий, отдельный edge, auth, UI, ошибки и приёмка |
| [ecosystem-package-readiness.md](integrations/ecosystem-package-readiness.md) | Проверенный срез local revisions/host pins и конкретные compatibility blockers |
| [20_TARGET_ARCHITECTURE.md](design/20_TARGET_ARCHITECTURE.md) | Самодостаточная цель Edufy: cells, имена, данные, взаимодействия, отложенное с триггерами |
| [integrations/README.md](integrations/README.md) | Требования к внешним пакетам и швам интеграции; реализации пакетов в переход не входят |
| [[Legal_Compliance]] | Чеклист ФЗ-152/242, AI Act, data inventory, sub-processors, pre-pilot гейты (пентест/РКН) |
| [[Load_Test_Plan]] | Нагрузочное: k6, сценарии LT-1..7, audio-гейт 20 сессий, G2-в 100 сессий |
| [[Phase2_Design_Drafts]] | Gated-черновики Phase 2: психотип-алгоритм, B2B RBAC/агрегация, биллинг |
| [[Архитектура и стек]] | Схема системы, латентный бюджет, barge-in, хостинг РФ, экономика |
| [[Выбор ИИ-моделей]] | Сравнение VLM/LLM/STT/TTS (июнь 2026), primary + fallback, circuit breaker |
| [[API_Endpoints (Edufy)]] | REST-контракт v1 + WebSocket-протокол сессии, rate limits |
| [[Agent_Design]] | Реестр AI-агентов (8 шт.), агентный слой (AgenTools-контракт), voice loop (Loqum), AI data contract v2 |
| [[Content_Engine]] | База знаний `kb_` (наследование страна→регион→школа→класс), пайплайн контента (видео-курсы), real-time видео-tutor v2 |
| [[Database_Schema (Edufy)]] | Полная модель данных v2 (49 новых таблиц, 13 доменов), согласия, кризис-события, retention |
| [[Security_Design]] | Классификация данных, STRIDE, OWASP, IDOR-матрица, prompt injection |
| [[Eval_Design]] | Eval-уровни L1–L4, метрики/пороги, кризис-recall, LLM-judge, гейт миграции |
| [[Observability_Design]] | SLO/SLI, метрики пайплайнов, алерты, PII-safe логирование |
| [Test_Strategy](Test_Strategy.md) | Адресные проверки, границы модулей, integration/release checkpoints и evidence |
| [Стоимость проверок и оптимизация](../../audits/2026-10-30-validation-performance/README.md) | Разбор runners/CI/Docker, исторические измерения и отдельное задание на ускорение |
| [[ИИ-ядро и педагогика]] | VLM/LLM-промпты, педагогические методики |
| [[Аналитика ученика]] | Real-time метрики, психотипы, дашборды |
| [[Решения v2 — закрытые вопросы (Edufy)]] | Закрытые открытые вопросы v2: принятые допущения и решения |
| `Evals/eval_set_v1.jsonl` | Стартовый eval-набор (seed, 15 примеров → 50+ к Фазе 0) |
| [`design/`](design/) | Постоянный дизайн-канон Edufy v2 (перенос D183): `01_CONCEPT`…`19_MODULE_MAP`, `domains/DP-01..13`, `processes/FSM-01..22` + `00_FSM_PATTERN`/`99_PROCESS_COVERAGE`, `30_roadmap/**`, `00_VISION`, `consolidation-map`, `delta-schema-v2`. Принятые решения и инварианты сохраняются; исторические roadmap-статусы не подтверждают runtime-готовность. |
