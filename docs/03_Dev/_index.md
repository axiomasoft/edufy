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
| [[План разработки]] | Инженерный план-исполнения: фазы 0–MVP по спринтам, spike-гейты, hardware-loop |
| [[BRD (Edufy)]] | Бизнес-требования: что делает сервис, F-требования, MVP-объём |
| [[PRD]] | User stories с AC (Given/When/Then), edge cases, RICE-приоритизация |
| [[ADR-001_tech_stack]] | ADR: Laravel 12 монолит + Reverb (закрывает противоречие FastAPI/Laravel) |
| [[ADR-002_ai_strategy]] | ADR: API-first MVP → self-hosted Фаза 2, eval-гейт миграции |
| [[ADR-003_prompt_architecture]] | ADR: промпт-архитектура — VLM + LLM (слоистый) + crisis-классификатор + методики |
| [[Phase0_SOP]] | SOP Phase 0: сбор тетрадей, анонимизация, VLM-спайк, скоринг под гейт G1 |
| [[Sprint1-2_tasks]] | Task-чеклист Sprint 1–2: миграции, consent-gate, IDOR, FSM, WS-скелет, CI |
| [[Sprint3-4_tasks]] | Task-чеклист Sprint 3–4: audio-transport гейт, STT/LLM/TTS, barge-in, crisis |
| [[Sprint5-6_tasks]] | Task-чеклист Sprint 5–6: Edge AI, смартфон-камера, diff-filter, VLM Sonnet |
| [[Sprint7-8_tasks]] | Task-чеклист Sprint 7–8: UI ученика, дашборд родителя, онбординг, E2E |
| [[Legal_Compliance]] | Чеклист ФЗ-152/242, AI Act, data inventory, sub-processors, pre-pilot гейты (пентест/РКН) |
| [[Load_Test_Plan]] | Нагрузочное: k6, сценарии LT-1..7, audio-гейт 20 сессий, G2-в 100 сессий |
| [[Phase2_Design_Drafts]] | Gated-черновики Phase 2: психотип-алгоритм, B2B RBAC/агрегация, биллинг |
| [[Архитектура и стек]] | Схема системы, латентный бюджет, barge-in, хостинг РФ, экономика |
| [[Выбор ИИ-моделей]] | Сравнение VLM/LLM/STT/TTS (июнь 2026), primary + fallback, circuit breaker |
| [[API_Endpoints (Edufy)]] | REST-контракт v1 + WebSocket-протокол сессии, rate limits |
| [[Agent_Design]] | FSM сессии, tool registry, бюджеты, контекст-архитектура, anti-injection |
| [[Database_Schema (Edufy)]] | Полная ER-схема, DDL, согласия, кризис-события, retention |
| [[Security_Design]] | Классификация данных, STRIDE, OWASP, IDOR-матрица, prompt injection |
| [[Eval_Design]] | Eval-уровни L1–L4, метрики/пороги, кризис-recall, LLM-judge, гейт миграции |
| [[Observability_Design]] | SLO/SLI, метрики пайплайнов, алерты, PII-safe логирование |
| [[Test_Strategy]] | Пирамида, coverage policy, mock vs real, CI-гейты |
| [[ИИ-ядро и педагогика]] | VLM/LLM-промпты, педагогические методики |
| [[Аналитика ученика]] | Real-time метрики, психотипы, дашборды |
| `Evals/eval_set_v1.jsonl` | Стартовый eval-набор (seed, 15 примеров → 50+ к Фазе 0) |
